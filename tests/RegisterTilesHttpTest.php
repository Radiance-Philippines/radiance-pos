<?php
use PHPUnit\Framework\TestCase;

/*
 * The Sales register's Tiles view through the web server (#188; owner, 2026-10-31: "in the settings page allow tile mode
 * an owner / admin can set default view. a person can set its own view."; dialog: "Item tiles to tap", "the list /
 * tiles is on the user profile"):
 *   - the register shows the person's own view (Profile), else the shop's default (Configuration > General), else List;
 *   - sales/tiles: the branch's items (its stock, its best sellers), a category, the search, a page at a time, only for
 *     whoever may sell;
 *   - a tile carries the value the search would pick, and sales/add takes it the same way;
 *   - Profile saves a person's own view (only their own, only a valid one); Configuration saves the shop's default,
 *     only for whoever has Settings;
 *   - Return mode (owner, 2026-11-09): no New item, and no return before the opening cash is verified.
 * The shop: the new-shop install (manager = the owner: every grant, branch 1 "stock"), a second branch Mandalagan (the
 * owner sells there too), kim (sales at branch 1 only), nora (Customers only: may not sell); 30 medicines and 3
 * vitamins with stock at both branches, a kit, and sales at branch 1 over the last days.
 */
require_once __DIR__ . '/../tools/new-shop.php';
require_once __DIR__ . '/fixtures/support_pass.php';

final class RegisterTilesHttpTest extends TestCase
{
    private static ?array $server = null;
    private static string $slug = '';
    private static string $dir = '';
    private static int $port = 0;
    private static ?PDO $db = null;
    private static string $secret = '';

    public static function setUpBeforeClass(): void
    {
        if (!function_exists('proc_open') || !function_exists('curl_init')) {
            return;
        }
        date_default_timezone_set('Asia/Manila');
        self::$slug = 'rpos-tiles-test-' . bin2hex(random_bytes(3));
        self::$dir = dirname(__DIR__) . '/dev/tenants/' . self::$slug;
        mkdir(self::$dir, 0700, true);
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::$port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        file_put_contents(self::$dir . '/.env', 'BASE_URL=http://127.0.0.1:' . self::$port . '/' . self::$slug . "/\nENV=local\nDB_DRIVER=sqlite\n");
        rpos_new_shop_build(self::$dir . '/pos.sqlite', ['company' => 'Tiles Test', 'address' => 'Bacolod', 'phone' => '', 'email' => '', 'location' => '',
            'admin_username' => 'manager', 'admin_password_hash' => password_hash('manager-password', PASSWORD_BCRYPT, ['cost' => 4])], dirname(__DIR__));
        $db = new PDO('sqlite:' . self::$dir . '/pos.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $db->exec("UPDATE app_config SET value = 'en-US' WHERE key = 'language_code'");
        $db->exec("UPDATE app_config SET value = 'english' WHERE key = 'language'");
        self::$db = $db;
        self::seed($db);
        self::$secret = rpos_test_support_key(self::$dir);
        self::$server = [proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . self::$port, dirname(__DIR__) . '/dev/router.php'],
            [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes
        ), $pipes];
        for ($i = 0; $i < 100; $i++) {
            $probe = @fsockopen('127.0.0.1', self::$port, $errno, $errstr, 0.1);
            if ($probe) {
                fclose($probe);
                break;
            }
            usleep(50000);
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$server !== null) {
            proc_terminate(self::$server[0]);
            proc_close(self::$server[0]);
        }
        self::$db = null;
        if (self::$dir !== '' && is_dir(self::$dir)) {
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::$dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($it as $f) {
                $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
            }
            rmdir(self::$dir);
        }
    }

    protected function setUp(): void
    {
        if (self::$server === null) {
            $this->markTestSkipped('needs proc_open and curl');
        }
        // every test starts from the List default and nobody's own choice
        self::$db->exec("DELETE FROM app_config WHERE key = 'rpos_register_view'");
        self::$db->exec("UPDATE employees SET register_view = ''");
    }

    private static function seed(PDO $db): void
    {
        $row = static function (string $table, array $values) use ($db): void {
            $db->prepare('INSERT INTO ' . $table . ' (' . implode(', ', array_keys($values)) . ') VALUES (' . implode(', ', array_fill(0, count($values), '?')) . ')')->execute(array_values($values));
        };
        $row('stock_locations', ['location_id' => 2, 'location_name' => 'Mandalagan', 'deleted' => 0]);
        $row('permissions', ['permission_id' => 'sales_mandalagan', 'module_id' => 'sales', 'location_id' => 2]);
        $row('grants', ['permission_id' => 'sales_mandalagan', 'person_id' => 2, 'menu_group' => '--']);
        foreach ([3 => ['Kim', 'Cruz', 'kim'], 7 => ['Nora', 'Reyes', 'nora']] as $id => [$first, $last, $user]) {
            $row('people', ['person_id' => $id, 'first_name' => $first, 'last_name' => $last, 'phone_number' => '', 'email' => '', 'address_1' => '', 'address_2' => '', 'city' => '', 'state' => '', 'zip' => '', 'country' => '', 'comments' => '']);
            $row('employees', ['username' => $user, 'password' => password_hash($user . '-password', PASSWORD_BCRYPT, ['cost' => 4]), 'person_id' => $id, 'deleted' => 0, 'hash_version' => 2, 'language' => '', 'language_code' => '']);
        }
        $row('grants', ['permission_id' => 'sales', 'person_id' => 3, 'menu_group' => 'home']);
        $row('grants', ['permission_id' => 'sales_stock', 'person_id' => 3, 'menu_group' => '--']);
        $row('grants', ['permission_id' => 'customers', 'person_id' => 7, 'menu_group' => 'home']);
        $item = static function (int $id, string $name, string $category, string $number, int $price) use ($row): void {
            $row('items', ['item_id' => $id, 'name' => $name, 'category' => $category, 'item_number' => $number, 'description' => '', 'cost_price' => (int) ($price / 2), 'unit_price' => $price,
                'allow_alt_description' => 0, 'is_serialized' => 0, 'stock_type' => 0, 'item_type' => 0, 'deleted' => 0, 'hsn_code' => '']);
            $row('item_quantities', ['item_id' => $id, 'location_id' => 1, 'quantity' => (10 + $id) * 1000]);
            $row('item_quantities', ['item_id' => $id, 'location_id' => 2, 'quantity' => (500 + $id) * 1000]);
        };
        for ($n = 1; $n <= 30; $n++) {
            $item($n, sprintf('Medicine %02d Tablet', $n), 'MEDICINE', 'MED-' . $n, 100 * $n);
        }
        $item(31, 'Vitamin C 500mg', 'VITAMINS', '4800000000031', 650);
        $item(32, 'Vitamin B Complex', 'VITAMINS', '4800000000032', 900);
        $item(33, 'Vitamin E 400 IU', 'VITAMINS', '4800000000033', 1200);
        $row('item_kits', ['item_kit_id' => 1, 'item_kit_number' => 'KIT-FLU', 'name' => 'Flu Care Pack', 'item_id' => 0, 'description' => '']);
        $row('item_kit_items', ['item_kit_id' => 1, 'item_id' => 2, 'quantity' => 1000, 'kit_sequence' => 0]);
        $row('item_kit_items', ['item_kit_id' => 1, 'item_id' => 31, 'quantity' => 1000, 'kit_sequence' => 1]);
        // sold lately at branch 1: Medicine 05 most, then Vitamin C, then Medicine 01 .. 08 one each
        $sale = static function (int $id, int $days, array $lines) use ($row): void {
            $row('sales', ['sale_id' => $id, 'sale_time' => date('Y-m-d H:i:s', strtotime('-' . $days . ' days')), 'employee_id' => 2, 'sale_status' => 0, 'sale_type' => 0]);
            $line = 0;
            foreach ($lines as $item => $qty) {
                $row('sales_items', ['sale_id' => $id, 'item_id' => $item, 'line' => ++$line, 'quantity_purchased' => $qty * 1000, 'item_cost_price' => 0, 'item_unit_price' => 100, 'item_location' => 1]);
            }
        };
        $sale(1, 1, [5 => 12, 31 => 6]);
        $sale(2, 3, [1 => 1, 2 => 1, 3 => 1, 4 => 1, 6 => 1, 7 => 1, 8 => 1]);
    }

    private static function request(string $jar, string $method, string $path, array $post = [], bool $htmx = false): array
    {
        $ch = curl_init('http://127.0.0.1:' . self::$port . '/' . self::$slug . '/' . $path);
        $got = [];
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_COOKIEJAR => $jar,
            CURLOPT_COOKIEFILE => $jar,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_HTTPHEADER => $htmx ? ['HX-Request: true'] : [],
            CURLOPT_HEADERFUNCTION => function ($ch, $h) use (&$got) {
                $p = strpos($h, ':');
                if ($p !== false) {
                    $got[strtolower(trim(substr($h, 0, $p)))] = trim(substr($h, $p + 1));
                }

                return strlen($h);
            },
        ]);
        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post));
        }
        $body = (string) curl_exec($ch);

        return [(int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), $got, $body];
    }

    /** [jar, CSRF token] of a person signed in */
    private static function sign_in(string $username, string $password): array
    {
        $jar = sys_get_temp_dir() . '/rpos-tiles-jar-' . bin2hex(random_bytes(4));
        [, , $page] = self::request($jar, 'GET', 'login');
        preg_match('/name="csrf_token" value="([0-9a-f]+)"/', $page, $m);
        self::request($jar, 'POST', 'login/submit', ['username' => $username, 'password' => $password, 'csrf_token' => $m[1] ?? '']);
        [, , $home] = self::request($jar, 'GET', 'home');
        preg_match('/<meta name="csrf-token" content="([0-9a-f]+)"/', $home, $t);

        return [$jar, $t[1] ?? ''];
    }

    private static function toast(array $headers): array
    {
        return (array) (json_decode((string) ($headers['hx-trigger'] ?? '{}'), true)['rpos-toast'] ?? []);
    }

    /** @return list<string> the tiles' values, in order */
    private static function tiles(string $html): array
    {
        preg_match_all('/data-rpos-tile="([^"]+)"/', $html, $m);

        return array_map(static fn (string $v): string => html_entity_decode($v, ENT_QUOTES), $m[1]);
    }

    private static function view_of(int $person): string
    {
        return (string) self::$db->query('SELECT register_view FROM employees WHERE person_id = ' . $person)->fetchColumn();
    }

    public function testTheRegisterShowsThePersonsOwnViewElseTheShopsDefaultElseList(): void
    {
        [$kim] = self::sign_in('kim', 'kim-password');
        $list = static function (string $html): bool {
            return str_contains($html, 'id="item_suggestions"') && !str_contains($html, 'id="rpos-tiles"');
        };
        $tiles = static function (string $html): bool {
            return str_contains($html, 'id="rpos-tiles"') && str_contains($html, 'data-rpos-tiles-search') && !str_contains($html, 'id="item_suggestions"')
                && str_contains($html, 'class="rpos-ticket" id="rpos-ticket"');
        };
        [$status, , $html] = self::request($kim, 'GET', 'sales');
        $this->assertSame(200, $status);
        $this->assertTrue($list($html), 'no default saved: List, as the register always was');

        self::$db->exec("INSERT INTO app_config (key, value) VALUES ('rpos_register_view', 'tiles')");
        [, , $html] = self::request($kim, 'GET', 'sales');
        $this->assertTrue($tiles($html), 'the shop\'s default: Tiles');
        $this->assertStringContainsString('hx-preserve="true"', $html, 'the panel is kept as the register redraws');

        self::$db->exec("UPDATE employees SET register_view = 'list' WHERE person_id = 3");
        [, , $html] = self::request($kim, 'GET', 'sales');
        $this->assertTrue($list($html), 'her own List wins over the shop\'s Tiles');

        // a redraw (an action) keeps the view
        self::$db->exec("UPDATE employees SET register_view = 'tiles' WHERE person_id = 3");
        self::$db->exec("UPDATE app_config SET value = 'list' WHERE key = 'rpos_register_view'");
        [$kim2, $token] = self::sign_in('kim', 'kim-password');
        [$status, , $html] = self::request($kim2, 'POST', 'sales/change_mode', ['csrf_token' => $token, 'mode' => 'sale'], true);
        $this->assertSame(200, $status);
        $this->assertTrue($tiles($html), 'her own Tiles over the shop\'s List, after an action too');
    }

    public function testTheTilesAreTheBranchsItemsATabOrASearchAPageAtATime(): void
    {
        [$kim] = self::sign_in('kim', 'kim-password');
        [$status, $headers, $html] = self::request($kim, 'GET', 'sales/tiles', [], true);
        $this->assertSame(200, $status);
        $this->assertStringContainsString('no-store', $headers['cache-control'] ?? '');
        foreach (['best', 'all', 'cat:MEDICINE', 'cat:VITAMINS', 'kits'] as $tab) {
            $this->assertStringContainsString('data-rpos-tab="' . $tab . '"', $html);
        }
        $this->assertStringContainsString('aria-selected="true" tabindex="0" data-rpos-tab="best"', $html, 'Best sellers first');
        $this->assertSame(['5', '31', '1', '2', '3', '4', '6', '7', '8'], self::tiles($html), 'the branch\'s best sellers, most sold first');
        $this->assertStringContainsString('Sold most at this branch in the last 30 days.', $html);
        $this->assertStringContainsString('aria-label="Add Medicine 05 Tablet, ₱5.00, 15 in stock"', $html, 'its price and its stock at branch 1');

        [, , $all] = self::request($kim, 'GET', 'sales/tiles?tab=all&q=&page=1', [], true);
        $this->assertCount(24, self::tiles($all));
        $this->assertStringContainsString('data-rpos-tiles-more="2"', $all);
        $this->assertStringContainsString('Show more (9 left)', $all, '33 items to sell');
        [, , $more] = self::request($kim, 'GET', 'sales/tiles?tab=all&q=&page=2', [], true);
        $this->assertStringStartsWith('<div data-rpos-tiles-page="2">', trim($more), 'a later page: only its tiles');
        $this->assertCount(9, self::tiles($more));
        $this->assertStringNotContainsString('data-rpos-tiles-more', $more, 'the last page');
        $this->assertStringNotContainsString('rpos-tiles-tabs', $more);

        [, , $vitamins] = self::request($kim, 'GET', 'sales/tiles?tab=' . rawurlencode('cat:VITAMINS') . '&q=&page=1', [], true);
        $this->assertSame(['32', '31', '33'], self::tiles($vitamins), 'one category, by name');
        $this->assertStringContainsString('aria-selected="true" tabindex="0" data-rpos-tab="cat:VITAMINS"', $vitamins);

        [, , $found] = self::request($kim, 'GET', 'sales/tiles?tab=best&q=vitamin&page=1', [], true);
        $this->assertSame(['32', '31', '33'], self::tiles($found));
        $this->assertStringContainsString('3 found for “vitamin”', $found);
        $this->assertStringContainsString('data-rpos-tiles-clear', $found);
        [, , $kit] = self::request($kim, 'GET', 'sales/tiles?tab=best&q=flu&page=1', [], true);
        $this->assertSame(['KIT 1'], self::tiles($kit), 'a kit, as the search offers it');
        [, , $none] = self::request($kim, 'GET', 'sales/tiles?tab=best&q=zzqx&page=1', [], true);
        $this->assertSame([], self::tiles($none));
        $this->assertStringContainsString('Nothing matches “zzqx”', $none);
        $this->assertStringContainsString('data-rpos-tiles-clear', $none, 'the way back');

        // the owner moves the register to Mandalagan: its stock there
        [$owner, $token] = self::sign_in('manager', 'manager-password');
        self::request($owner, 'POST', 'sales/change_mode', ['csrf_token' => $token, 'mode' => 'sale', 'stock_location' => '2'], true);
        [, , $there] = self::request($owner, 'GET', 'sales/tiles?tab=all&q=&page=1', [], true);
        $this->assertStringContainsString('aria-label="Add Medicine 05 Tablet, ₱5.00, 505 in stock"', $there);
        $this->assertStringNotContainsString('data-rpos-tab="best"', $there, 'nothing sold at Mandalagan yet: no Best sellers');
    }

    public function testOnlyWhoeverMaySellGetsTheTiles(): void
    {
        [$nora] = self::sign_in('nora', 'nora-password');
        [$status] = self::request($nora, 'GET', 'sales/tiles', [], true);
        $this->assertSame(403, $status);
        [$status] = self::request($nora, 'GET', 'sales/tile_pic/1');
        $this->assertSame(403, $status);
        $nobody = sys_get_temp_dir() . '/rpos-tiles-jar-' . bin2hex(random_bytes(4));
        [$status, $headers] = self::request($nobody, 'GET', 'sales/tiles', [], true);
        $this->assertSame(401, $status, 'signed out: the panel says so');
        $this->assertStringEndsWith('/login', $headers['hx-redirect'] ?? '');
        [$kim] = self::sign_in('kim', 'kim-password');
        [$status] = self::request($kim, 'GET', 'sales/tile_pic/1');
        $this->assertSame(404, $status, 'an item without a picture');
    }

    public function testAShopWithNoItemsSaysHowToAddOneToWhoeverMay(): void
    {
        self::$db->exec('UPDATE items SET deleted = 1');
        self::$db->exec('DELETE FROM item_kit_items');
        self::$db->exec('DELETE FROM item_kits');
        try {
            [$owner] = self::sign_in('manager', 'manager-password');
            [$status, , $html] = self::request($owner, 'GET', 'sales/tiles', [], true);
            $this->assertSame(200, $status);
            $this->assertSame([], self::tiles($html));
            $this->assertStringContainsString('No items yet', $html);
            $this->assertStringContainsString('data-rpos-tiles-new-item', $html, 'the owner may add items: Add an item');
            $this->assertStringNotContainsString('rpos-tiles-tabs', $html, 'no tabs over nothing');
            // #299: Return mode keeps the panel and shows its own words, never how to add an item
            $this->assertStringContainsString('<p class="rpos-tiles-state-text" data-rpos-tiles-sale-only>Add the shop', $html);
            $this->assertStringContainsString('<p class="rpos-tiles-state-text" data-rpos-tiles-return-only>Nothing to return yet: a return is for an item the shop has sold.</p>', $html);
            [$kim] = self::sign_in('kim', 'kim-password');
            [, , $html] = self::request($kim, 'GET', 'sales/tiles', [], true);
            $this->assertStringContainsString('Ask the owner or a manager to add the shop', htmlspecialchars_decode($html, ENT_QUOTES));
            $this->assertStringNotContainsString('data-rpos-tiles-new-item', $html, 'a cashier without Items: who to ask, no button');
            $this->assertStringContainsString('data-rpos-tiles-sale-only>Ask the owner', htmlspecialchars_decode($html, ENT_QUOTES));
            $this->assertStringContainsString('data-rpos-tiles-return-only>Nothing to return yet', $html);
        } finally {
            self::$db->exec('UPDATE items SET deleted = 0');
            self::$db->exec("INSERT INTO item_kits (item_kit_id, item_kit_number, name, item_id, description) VALUES (1, 'KIT-FLU', 'Flu Care Pack', 0, '')");
            self::$db->exec('INSERT INTO item_kit_items (item_kit_id, item_id, quantity, kit_sequence) VALUES (1, 2, 1000, 0), (1, 31, 1000, 1)');
        }
    }

    public function testATapAddsExactlyWhatPickingFromTheSearchAdds(): void
    {
        [$kim, $token] = self::sign_in('kim', 'kim-password');
        foreach (['Medicine 07' => '7', 'Flu Care' => 'KIT 1'] as $term => $value) {
            [, , $suggestions] = self::request($kim, 'GET', 'sales/item_search?item=' . rawurlencode($term), [], true);
            preg_match('/data-value="([^"]+)"/', $suggestions, $picked);
            $this->assertSame($value, html_entity_decode($picked[1] ?? '', ENT_QUOTES), 'the search offers ' . $value);
            [, , $tiles] = self::request($kim, 'GET', 'sales/tiles?tab=best&q=' . rawurlencode($term) . '&page=1', [], true);
            $this->assertSame([$value], self::tiles($tiles), 'the tile carries the same value');
        }

        [$status, , $html] = self::request($kim, 'POST', 'sales/add', ['csrf_token' => $token, 'item' => '7'], true);
        $this->assertSame(200, $status);
        $this->assertMatchesRegularExpression('/<tbody class="cart-line-group[^"]*" id="cart_\d+" data-line="\d+" data-item-id="7" data-qty="1(\.0+)?"/', $html, 'the line, with the item and its quantity for the tile\'s count');
        $this->assertStringContainsString('Medicine 07 Tablet', $html);
        [, , $html] = self::request($kim, 'POST', 'sales/add', ['csrf_token' => $token, 'item' => '7'], true);
        preg_match_all('/data-item-id="7" data-qty="([^"]+)"/', $html, $qty);
        $this->assertSame(2.0, array_sum(array_map('floatval', $qty[1])), 'a second tap: two of it');
        [, , $html] = self::request($kim, 'POST', 'sales/add', ['csrf_token' => $token, 'item' => 'KIT 1'], true);
        $this->assertStringContainsString('data-item-id="2"', $html, 'the kit\'s items, as the search adds it');
        $this->assertStringContainsString('data-item-id="31"', $html);
        self::request($kim, 'POST', 'sales/cancel', ['csrf_token' => $token], true);
    }

    public function testProfileSavesAPersonsOwnViewAndConfigurationTheShopsDefault(): void
    {
        [$kim, $token] = self::sign_in('kim', 'kim-password');
        [, , $profile] = self::request($kim, 'GET', 'home/profile', [], true);
        $this->assertStringContainsString('id="rpos-profile-register"', $profile);
        $this->assertStringContainsString('Shop\'s default (List)', htmlspecialchars_decode($profile, ENT_QUOTES));
        $this->assertMatchesRegularExpression('/<li class="active"><a href="#" role="button" data-register-view="" aria-pressed="true"/', $profile, 'following the shop');

        [$status, $headers, $html] = self::request($kim, 'POST', 'home/register_view', ['csrf_token' => $token, 'view' => 'tiles'], true);
        $this->assertSame(200, $status);
        $this->assertSame('tiles', self::view_of(3));
        $this->assertSame('success', self::toast($headers)['type'] ?? '');
        $this->assertSame('Saved. Your Sales register view: Tiles.', self::toast($headers)['message'] ?? '');
        $this->assertSame('tiles', json_decode($headers['hx-trigger'], true)['rpos-register-view']['view'] ?? null);
        $this->assertMatchesRegularExpression('/<li class="active"><a href="#" role="button" data-register-view="tiles" aria-pressed="true"/', $html, 'the switch drawn again');

        [$status, $headers] = self::request($kim, 'POST', 'home/register_view', ['csrf_token' => $token, 'view' => 'grid'], true);
        $this->assertSame(422, $status);
        $this->assertSame('danger', self::toast($headers)['type'] ?? '');
        $this->assertSame('tiles', self::view_of(3), 'kept as it was');
        [$status] = self::request($kim, 'POST', 'home/register_view', ['csrf_token' => $token, 'view' => ''], true);
        $this->assertSame(200, $status);
        $this->assertSame('', self::view_of(3), 'back to the shop\'s default');
        [$status] = self::request($kim, 'GET', 'home/register_view', [], true);
        $this->assertSame(405, $status, 'a write is a POST');

        [$nora, $nora_token] = self::sign_in('nora', 'nora-password');
        [, , $profile] = self::request($nora, 'GET', 'home/profile', [], true);
        $this->assertStringNotContainsString('rpos-profile-register', $profile, 'who may not sell has no register view');
        [$status] = self::request($nora, 'POST', 'home/register_view', ['csrf_token' => $nora_token, 'view' => 'tiles'], true);
        $this->assertSame(403, $status);
        $this->assertSame('', self::view_of(7));

        // the shop's default: Configuration > General, Radiance support's (Settings are the system user's,
        // core/Support::SYSTEM_ONLY: the owner sees it, a save refused)
        [$manager, $manager_token] = self::sign_in('manager', 'manager-password');
        [$status, $headers] = self::request($manager, 'POST', 'config/save_general', ['csrf_token' => $manager_token, 'rpos_register_view' => 'tiles'], true);
        $this->assertSame(403, $status);
        $this->assertSame('Only Radiance can change this. Ask Radiance support.', self::toast($headers)['message'] ?? '');
        $owner = sys_get_temp_dir() . '/rpos-tiles-jar-' . bin2hex(random_bytes(4));
        $this->assertSame(302, self::request($owner, 'GET', rpos_test_support_path(self::$secret, self::$slug))[0], 'Radiance support signed in');
        [, , $general] = self::request($owner, 'GET', 'config/tab/general', [], true);
        [, , $page] = self::request($owner, 'GET', 'home');
        preg_match('/<meta name="csrf-token" content="([0-9a-f]+)"/', $page, $m);
        $owner_token = $m[1] ?? '';
        $this->assertStringContainsString('id="rpos-config-register"', $general);
        $this->assertMatchesRegularExpression('/name="rpos_register_view" id="rpos_register_view_list" value="list" checked/', $general, 'List until it is saved');
        [$status, $headers] = self::request($owner, 'POST', 'config/save_general', ['csrf_token' => $owner_token, 'rpos_register_view' => 'tiles'], true);
        $this->assertSame(200, $status);
        $this->assertSame('success', self::toast($headers)['type'] ?? '');
        $this->assertSame('tiles', (string) self::$db->query("SELECT value FROM app_config WHERE key = 'rpos_register_view'")->fetchColumn());
        [, , $profile] = self::request($kim, 'GET', 'home/profile', [], true);
        $this->assertStringContainsString('Shop\'s default (Tiles)', htmlspecialchars_decode($profile, ENT_QUOTES));
        [, $headers] = self::request($owner, 'POST', 'config/save_general', ['csrf_token' => $owner_token, 'rpos_register_view' => 'grid'], true);
        $this->assertSame('danger', self::toast($headers)['type'] ?? '');
        $this->assertSame('tiles', (string) self::$db->query("SELECT value FROM app_config WHERE key = 'rpos_register_view'")->fetchColumn());
        [$status] = self::request($kim, 'POST', 'config/save_general', ['csrf_token' => $token, 'rpos_register_view' => 'list'], true);
        $this->assertSame(403, $status, 'a cashier has no Settings');
        $this->assertSame('tiles', (string) self::$db->query("SELECT value FROM app_config WHERE key = 'rpos_register_view'")->fetchColumn());
    }

    /**
     * Return mode has no New item (owner, 2026-11-09: "sa return mode dapat bawal mag return ng product na hindi pa naman
     * na cecreate"; his dialog: "Hide it"): the button goes, the Tiles' own Add item too, and an item saved from a form
     * opened before the mode changed is refused, never added as a return
     */
    public function testReturnModeHidesNewItemAndNeverReturnsANewItem(): void
    {
        [$owner, $token] = self::sign_in('manager', 'manager-password');
        [, , $html] = self::request($owner, 'GET', 'sales');
        $this->assertStringContainsString('id="new_item_button"', $html, 'Sale mode: the owner may add an item');
        $this->assertStringContainsString('id="register_wrapper" data-rpos-mode="sale"', $html);
        [$status, , $html] = self::request($owner, 'POST', 'sales/change_mode', ['csrf_token' => $token, 'mode' => 'return'], true);
        $this->assertSame(200, $status);
        $this->assertStringNotContainsString('id="new_item_button"', $html, 'Return mode: no New item');
        $this->assertStringContainsString('id="register_wrapper" data-rpos-mode="return"', $html);
        $css = (string) file_get_contents(dirname(__DIR__) . '/public/css/rpos-tiles.css');
        $this->assertStringContainsString('#rpos #register_wrapper[data-rpos-mode="return"] [data-rpos-tiles-new-item] { display: none; }', $css, 'the kept Tiles panel follows the mode');
        // and its empty state's words (#299): one of the two shows, by the mode
        $this->assertStringContainsString('#rpos #register_wrapper[data-rpos-mode="return"] [data-rpos-tiles-sale-only] { display: none; }', $css);
        $this->assertStringContainsString('#rpos #register_wrapper:not([data-rpos-mode="return"]) [data-rpos-tiles-return-only] { display: none; }', $css);

        // a New item form saved after the mode changed: refused, nothing in the sale
        [$status, $headers, $body] = self::request($owner, 'POST', 'sales/add', ['csrf_token' => $token, 'item' => '5', 'new_item' => '1'], true);
        $this->assertSame(409, $status);
        $this->assertSame('#rpos-register-messages', $headers['hx-retarget'] ?? '');
        $this->assertStringContainsString("A new item was never sold, so it can't be returned. Switch to Sale to sell it.", htmlspecialchars_decode($body, ENT_QUOTES));
        [, , $html] = self::request($owner, 'POST', 'sales/change_mode', ['csrf_token' => $token, 'mode' => 'return'], true);
        $this->assertStringNotContainsString('sales/delete_item/', $html, 'the sale stays empty');
        // a scan in Return mode is a return as before
        [$status, , $html] = self::request($owner, 'POST', 'sales/add', ['csrf_token' => $token, 'item' => '5'], true);
        $this->assertSame(200, $status);
        $this->assertStringContainsString('sales/delete_item/', $html);
        self::request($owner, 'POST', 'sales/cancel', ['csrf_token' => $token], true);
        // in Sale mode the New item form's item goes into the sale
        self::request($owner, 'POST', 'sales/change_mode', ['csrf_token' => $token, 'mode' => 'sale'], true);
        [$status, , $html] = self::request($owner, 'POST', 'sales/add', ['csrf_token' => $token, 'item' => '5', 'new_item' => '1'], true);
        $this->assertSame(200, $status);
        $this->assertStringContainsString('sales/delete_item/', $html);
        self::request($owner, 'POST', 'sales/cancel', ['csrf_token' => $token], true);

        $js = (string) file_get_contents(dirname(__DIR__) . '/ts/rpos-sales.ts');
        $this->assertStringContainsString("if (wrapper && wrapper.getAttribute('data-rpos-mode') === 'return') { return; }", $js, 'the form saved in Return mode adds nothing');
        $this->assertStringContainsString("flag.name = 'new_item';", $js);
        // the flag goes with its code into the scan queue, and with the add however long it waited behind another (#291)
        $scan = (string) file_get_contents(dirname(__DIR__) . '/ts/rpos-scan.ts');
        $this->assertStringContainsString("queue.push({ code: code, newItem: !!f.querySelector('input[name=\"new_item\"]') });", $scan);
        $this->assertStringContainsString("values: next.newItem ? { item: code, new_item: '1' } : { item: code } })", $scan);
    }

    /**
     * No return before the opening cash is verified (owner, 2026-11-09: "bawal mag return pag hindi pa naveverify ang
     * cash count"; his dialog: "Same card as a sale"): Return mode shows the card a sale shows, Return is no longer a
     * way out on it, a scan waits on the card, and once the count is open the register is back in Return mode with it
     */
    public function testAReturnWaitsForTheOpeningCashLikeASale(): void
    {
        self::$db->exec("INSERT INTO app_config (key, value) VALUES ('rpos_cash_open_required', '1') ON CONFLICT (key) DO UPDATE SET value = '1'");
        try {
            [$kim, $token] = self::sign_in('kim', 'kim-password');
            [, , $html] = self::request($kim, 'GET', 'sales');
            $this->assertStringContainsString('data-rpos-cash-open', $html, 'Sale mode: the card');
            $this->assertStringNotContainsString('id="rpos-cash-open-return"', $html, 'Return is not a way around it');
            $this->assertStringNotContainsString('"mode":"return"', $html);
            [$status, , $html] = self::request($kim, 'POST', 'sales/change_mode', ['csrf_token' => $token, 'mode' => 'return'], true);
            $this->assertSame(200, $status);
            $this->assertStringContainsString('data-rpos-cash-open', $html, 'Return mode: the same card');
            $this->assertStringNotContainsString('sales/delete_item/', $html);
            [, , $html] = self::request($kim, 'POST', 'sales/add', ['csrf_token' => $token, 'item' => '5'], true);
            $this->assertStringContainsString('data-rpos-cash-open', $html, 'a scan waits on the card');
            $this->assertStringContainsString('<input type="hidden" name="item" value="5">', $html);
            $this->assertSame(0, (int) self::$db->query('SELECT COUNT(*) FROM cash_up')->fetchColumn());
            [$status, , $html] = self::request($kim, 'POST', 'sales/open_cash', ['csrf_token' => $token, 'open_amount_cash' => '1,000.00', 'item' => '5'], true);
            $this->assertSame(200, $status);
            $this->assertSame(1, (int) self::$db->query('SELECT COUNT(*) FROM cash_up WHERE deleted = 0')->fetchColumn(), 'the opening cash is verified');
            $this->assertStringNotContainsString('data-rpos-cash-open', $html);
            $this->assertStringContainsString('id="register_wrapper" data-rpos-mode="return"', $html, 'back in Return mode');
            $this->assertStringContainsString('sales/delete_item/', $html, 'with the scan, as a return');
            self::request($kim, 'POST', 'sales/cancel', ['csrf_token' => $token], true);
            self::request($kim, 'POST', 'sales/change_mode', ['csrf_token' => $token, 'mode' => 'sale'], true);
        } finally {
            self::$db->exec("UPDATE app_config SET value = '0' WHERE key = 'rpos_cash_open_required'");
            self::$db->exec('DELETE FROM cash_up');
            self::$db->exec('DELETE FROM rpos_cash_shifts');
        }
    }
}

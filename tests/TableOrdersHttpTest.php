<?php
use PHPUnit\Framework\TestCase;

/*
 * A table's order over HTTP (#392, tables and kitchen T5; owner, 2026-11-18: "any cashier/server with the table grant", shared
 * by the floor), through Trongate, modules/guard and the Sales controller, on a throwaway shop under dev/tenants (made as
 * tools/new-shop.php makes one, removed afterwards) served by `php -S` with dev/router.php:
 *   - a person with tables_serve opens a free table (POST sales/open_table), adds, and Holds: one held sale at the table and
 *     one order; opens it again and adds, holds again: still one; another person with the grant resumes the same order
 *     (open_table, or Resume by its id) and it is in her On hold list, whoever opened it;
 *   - sales/table_orders is the floor as JSON: each table free or with its order;
 *   - a person with Sales but not tables_serve is refused (403, said plainly, logged) on open_table, table_orders and Resume
 *     of the order, and never sees it in On hold; her own plain hold is hers as before and no one else's;
 *   - with the shop's Table switch off, open_table says so and opens nothing; with the admin's feature off the addresses
 *     answer 403 "not in this shop".
 * The engine (one order per table, receipt number at completion, state kept): tests/TableOrdersTest.php.
 */
require_once __DIR__ . '/../tools/new-shop.php';

final class TableOrdersHttpTest extends TestCase
{
    private const NOT_SERVED = "Only people who serve tables can open or change a table's order.";

    private static ?array $server = null;
    private static string $slug = '';
    private static string $dir = '';
    private static int $port = 0;
    private static ?PDO $db = null;

    public static function setUpBeforeClass(): void
    {
        if (!function_exists('proc_open') || !function_exists('curl_init')) {
            return;
        }
        self::$slug = 'rpos-tables-test-' . bin2hex(random_bytes(3));
        self::$dir = dirname(__DIR__) . '/dev/tenants/' . self::$slug;
        mkdir(self::$dir, 0700, true);
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::$port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        file_put_contents(self::$dir . '/.env', 'BASE_URL=http://127.0.0.1:' . self::$port . '/' . self::$slug . "/\nENV=local\nDB_DRIVER=sqlite\n");
        rpos_new_shop_build(self::$dir . '/pos.sqlite', ['company' => 'Tables Test', 'address' => 'Lipa', 'phone' => '', 'email' => '', 'location' => '',
            'admin_username' => 'manager', 'admin_password_hash' => password_hash('manager-password', PASSWORD_BCRYPT, ['cost' => 4])], dirname(__DIR__));
        $db = new PDO('sqlite:' . self::$dir . '/pos.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $db->exec("UPDATE app_config SET value = 'en-US' WHERE key = 'language_code'");
        $db->exec("UPDATE app_config SET value = 'english' WHERE key = 'language'");
        self::$db = $db;
        self::seed($db);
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
        if (self::$slug !== '') {
            @unlink(\Radiance\Features::file(dirname(__DIR__) . '/dev', self::$slug));
        }
        if (self::$dir !== '' && is_dir(self::$dir)) {
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::$dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($it as $f) {
                $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
            }
            rmdir(self::$dir);
        }
        foreach (glob(sys_get_temp_dir() . '/rpos-tables-jar-*') ?: [] as $jar) {
            @unlink($jar);
        }
    }

    protected function setUp(): void
    {
        if (self::$server === null) {
            $this->markTestSkipped('needs proc_open and curl');
        }
        self::$db->exec('DELETE FROM rpos_table_orders');
        self::$db->exec('DELETE FROM sales_items');
        self::$db->exec('DELETE FROM sales');
        self::$db->exec("DELETE FROM sqlite_sequence WHERE name IN ('sales', 'rpos_table_orders')"); // each test's first sale is 1 again
        self::$db->exec("UPDATE app_config SET value = '1' WHERE key = 'dinner_table_enable'");
        self::features([]);
    }

    /**
     * ana (3) and ben (5) serve tables (Sales and tables_serve); cy (7) has Sales only. Tables 1 "T1", 2 "T2"; the shop's Table
     * switch on. Items 1 and 2 (not stocked).
     */
    private static function seed(PDO $db): void
    {
        $row = static function (string $table, array $values) use ($db): void {
            $db->prepare('INSERT INTO ' . $table . ' (' . implode(', ', array_keys($values)) . ') VALUES (' . implode(', ', array_fill(0, count($values), '?')) . ')')->execute(array_values($values));
        };
        foreach ([3 => ['Ana', 'Cruz', 'ana', true], 5 => ['Ben', 'Santos', 'ben', true], 7 => ['Cy', 'Reyes', 'cy', false]] as $id => [$first, $last, $user, $serves]) {
            $row('people', ['person_id' => $id, 'first_name' => $first, 'last_name' => $last, 'phone_number' => '', 'email' => '', 'address_1' => '', 'address_2' => '', 'city' => '', 'state' => '', 'zip' => '', 'country' => '', 'comments' => '']);
            $row('employees', ['username' => $user, 'password' => password_hash($user . '-password', PASSWORD_BCRYPT, ['cost' => 4]), 'person_id' => $id, 'deleted' => 0, 'hash_version' => 2, 'language' => '', 'language_code' => '']);
            $row('grants', ['permission_id' => 'sales', 'person_id' => $id, 'menu_group' => 'home']);
            $row('grants', ['permission_id' => 'sales_stock', 'person_id' => $id, 'menu_group' => '--']);
            if ($serves) {
                $row('grants', ['permission_id' => 'tables_serve', 'person_id' => $id, 'menu_group' => '--']);
            }
        }
        $db->exec("INSERT OR REPLACE INTO app_config (key, value) VALUES ('dinner_table_enable', '1')");
        $db->exec('DELETE FROM dinner_tables');
        foreach ([1 => 'T1', 2 => 'T2'] as $id => $name) {
            $row('dinner_tables', ['dinner_table_id' => $id, 'name' => $name, 'status' => 0, 'deleted' => 0]);
        }
        foreach ([1 => 'Soup', 2 => 'Rice'] as $id => $name) {
            $row('items', ['item_id' => $id, 'name' => $name, 'category' => 'Food', 'description' => '', 'cost_price' => 500, 'unit_price' => 10000,
                'allow_alt_description' => 0, 'is_serialized' => 0, 'stock_type' => 1, 'item_type' => 0, 'deleted' => 0]);
            $row('item_quantities', ['item_id' => $id, 'location_id' => 1, 'quantity' => 10000]);
        }
    }

    /** The admin's file of the shop: the features that are off */
    private static function features(array $off): void
    {
        $file = \Radiance\Features::file(dirname(__DIR__) . '/dev', self::$slug);
        if ($off === []) {
            @unlink($file);

            return;
        }
        @mkdir(dirname($file), 0700, true);
        file_put_contents($file, json_encode(['v' => 1, 'off' => $off, 'by' => 'staff@radianceph.com', 'at' => time()]));
    }

    /** @return array{0: int, 1: array<string, string>, 2: string} */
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

    /** [jar, CSRF token] of a person signed in, the register open */
    private static function sign_in(string $username): array
    {
        $jar = sys_get_temp_dir() . '/rpos-tables-jar-' . bin2hex(random_bytes(4));
        [, , $page] = self::request($jar, 'GET', 'login');
        preg_match('/name="csrf_token" value="([0-9a-f]+)"/', $page, $m);
        [$status] = self::request($jar, 'POST', 'login/submit', ['username' => $username, 'password' => $username . '-password', 'csrf_token' => $m[1] ?? '']);
        TestCase::assertSame(302, $status);
        [$status, , $register] = self::request($jar, 'GET', 'sales');
        TestCase::assertSame(200, $status, 'the register opens for ' . $username);
        preg_match('/<meta name="csrf-token" content="([0-9a-f]+)"/', $register, $t);
        TestCase::assertNotEmpty($t[1] ?? '', 'signed in as ' . $username);

        return [$jar, $t[1]];
    }

    private static function post(string $jar, string $token, string $path, array $post = []): array
    {
        return self::request($jar, 'POST', $path, $post + ['csrf_token' => $token], true);
    }

    /** The sale ids the On hold dialog lists */
    private static function on_hold(string $jar): array
    {
        [$status, , $html] = self::request($jar, 'GET', 'sales/suspended', [], true);
        TestCase::assertSame(200, $status);
        preg_match_all('#hx-vals=\'\{&quot;suspended_sale_id&quot;:&quot;(\d+)&quot;\}\'#', $html, $m);

        return array_map('intval', $m[1]);
    }

    private static function orders(): array
    {
        return self::$db->query('SELECT sale_id, dinner_table_id, state, opened_by FROM rpos_table_orders ORDER BY order_id')->fetchAll(PDO::FETCH_ASSOC);
    }

    private static function last_activity(): int
    {
        return (int) self::$db->query('SELECT COALESCE(MAX(activity_id), 0) FROM rpos_activity')->fetchColumn();
    }

    public function test_a_table_order_is_one_held_sale_shared_by_the_people_who_serve_tables(): void
    {
        [$ana, $at] = self::sign_in('ana');
        [$status, , $body] = self::post($ana, $at, 'sales/open_table', ['table_id' => '1']);
        $this->assertSame(200, $status);
        $this->assertStringNotContainsString('does not use tables', $body);
        self::post($ana, $at, 'sales/add', ['item' => '1']);
        [$status] = self::post($ana, $at, 'sales/suspend');
        $this->assertSame(200, $status);
        $this->assertSame([['sale_id' => 1, 'dinner_table_id' => 1, 'state' => 'open', 'opened_by' => 3]], self::orders());
        $this->assertSame(['1', '1', '3'], array_map('strval', array_values(self::$db->query('SELECT sale_status, dinner_table_id, employee_id FROM sales WHERE sale_id = 1')->fetch(PDO::FETCH_ASSOC))));

        // opened again: the order comes back; adding and holding again keeps one order and one sale
        [, , $body] = self::post($ana, $at, 'sales/open_table', ['table_id' => '1']);
        $this->assertStringContainsString('Soup', $body);
        self::post($ana, $at, 'sales/add', ['item' => '2']);
        self::post($ana, $at, 'sales/suspend');
        $this->assertCount(1, self::orders());
        $this->assertSame(1, (int) self::$db->query('SELECT COUNT(*) FROM sales')->fetchColumn());
        $this->assertSame(2, (int) self::$db->query('SELECT COUNT(*) FROM sales_items WHERE sale_id = 1')->fetchColumn());

        // ben, who did not open it, has it in On hold and resumes it by the table or by its id
        [$ben, $bt] = self::sign_in('ben');
        $this->assertSame([1], self::on_hold($ben));
        [$status, , $body] = self::post($ben, $bt, 'sales/open_table', ['table_id' => '1']);
        $this->assertSame(200, $status);
        $this->assertStringContainsString('Rice', $body);
        self::post($ben, $bt, 'sales/suspend');
        [$status, , $body] = self::post($ben, $bt, 'sales/unsuspend', ['suspended_sale_id' => '1']);
        $this->assertSame(200, $status);
        $this->assertStringContainsString('Soup', $body);
        $this->assertCount(1, self::orders(), 'still the one order');
        $this->assertSame(3, (int) self::$db->query('SELECT employee_id FROM sales WHERE sale_id = 1')->fetchColumn(), 'its server is still ana');
    }

    public function test_the_floor_is_json_free_or_with_its_order(): void
    {
        [$ana, $at] = self::sign_in('ana');
        self::post($ana, $at, 'sales/open_table', ['table_id' => '2']);
        self::post($ana, $at, 'sales/add', ['item' => '1']);
        self::post($ana, $at, 'sales/suspend');
        [$status, $headers, $body] = self::request($ana, 'GET', 'sales/table_orders');
        $this->assertSame(200, $status);
        $this->assertStringStartsWith('application/json', $headers['content-type'] ?? '');
        $floor = json_decode($body, true)['tables'];
        $this->assertSame(['T1', 'free', null], [$floor[0]['name'], $floor[0]['status'], $floor[0]['order']]);
        $this->assertSame(['T2', 'ordering', 1, 'Ana Cruz', 1], [$floor[1]['name'], $floor[1]['status'], $floor[1]['order']['sale_id'], $floor[1]['order']['server'], $floor[1]['order']['lines']]);
        $this->assertCount(2, $floor);
    }

    public function test_someone_without_tables_serve_is_refused_and_does_not_see_the_order(): void
    {
        [$ana, $at] = self::sign_in('ana');
        self::post($ana, $at, 'sales/open_table', ['table_id' => '1']);
        self::post($ana, $at, 'sales/add', ['item' => '1']);
        self::post($ana, $at, 'sales/suspend');

        [$cy, $ct] = self::sign_in('cy');
        $after = self::last_activity();
        $before = self::orders();
        foreach ([['open_table', ['table_id' => '1']], ['open_table', ['table_id' => '2']], ['unsuspend', ['suspended_sale_id' => '1']]] as [$path, $post]) {
            [$status, , $body] = self::post($cy, $ct, 'sales/' . $path, $post);
            $this->assertSame(403, $status, $path);
            $this->assertStringContainsString(self::NOT_SERVED, html_entity_decode($body, ENT_QUOTES), $path);
        }
        [$status, , $body] = self::request($cy, 'GET', 'sales/table_orders');
        $this->assertSame(403, $status);
        $this->assertStringContainsString(self::NOT_SERVED, html_entity_decode($body, ENT_QUOTES));
        $this->assertSame($before, self::orders());
        $this->assertSame([], self::on_hold($cy), 'the floor\'s order is not in her list');
        $refused = self::$db->query("SELECT summary FROM rpos_activity WHERE action = 'sale.refused' AND person_id = 7 AND activity_id > $after")->fetchAll(PDO::FETCH_COLUMN);
        $this->assertCount(4, $refused, 'each refusal logged');

        // her own plain hold is hers as before: nobody else's, and no table
        self::post($cy, $ct, 'sales/add', ['item' => '2']);
        self::post($cy, $ct, 'sales/suspend');
        $this->assertSame([2], self::on_hold($cy));
        $this->assertNull(self::$db->query('SELECT dinner_table_id FROM sales WHERE sale_id = 2')->fetchColumn());
        [$ben] = self::sign_in('ben');
        $this->assertSame([1], self::on_hold($ben), 'ben serves tables, so he sees the floor\'s order and not cy\'s plain hold');
        $this->assertCount(1, self::orders());
    }

    public function test_with_the_table_switch_or_the_feature_off_nothing_opens(): void
    {
        [$ana, $at] = self::sign_in('ana');
        self::$db->exec("UPDATE app_config SET value = '0' WHERE key = 'dinner_table_enable'");
        [$status, , $body] = self::post($ana, $at, 'sales/open_table', ['table_id' => '1']);
        $this->assertSame(200, $status);
        $this->assertStringContainsString('This shop does not use tables.', $body);
        self::post($ana, $at, 'sales/add', ['item' => '1']);
        self::post($ana, $at, 'sales/suspend');
        $this->assertSame([], self::orders());
        $this->assertNull(self::$db->query('SELECT dinner_table_id FROM sales WHERE sale_id = 1')->fetchColumn(), 'a plain hold, no table');

        self::$db->exec("UPDATE app_config SET value = '1' WHERE key = 'dinner_table_enable'");
        self::features(['tables']);
        [$status] = self::post($ana, $at, 'sales/open_table', ['table_id' => '1']);
        $this->assertSame(403, $status, 'the admin has tables off: not in this shop');
        $this->assertSame(403, self::request($ana, 'GET', 'sales/table_orders')[0]);
        $this->assertSame(200, self::request($ana, 'GET', 'sales')[0], 'the register itself is as ever');
        $this->assertSame([], self::orders());
    }
}

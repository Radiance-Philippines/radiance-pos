<?php
use PHPUnit\Framework\TestCase;
use Radiance\SupportPass;

/*
 * The Investigation page (#131, modules/investigation) through the web server: Radiance support's own session only (on
 * its menu, 404 for the shop's people and while viewing as one of them), read only, and each check finding exactly the
 * case seeded for it in a new shop (dev/router.php): sold below cost (with the SC/PWD 20% and a wrong cost apart), split
 * receivings, voids (by the same person, late, rung again cheaper), returns (no sale before, cash), an SC/PWD ID with two
 * names, a price lowered and put back, stock cut by hand without a reason, a short cash count, a sale at an hour the
 * shop never sells, a temporary item, a suspended sale never finished, a deletion; and the person with the voids marked
 * against the shop's median.
 */
require_once __DIR__ . '/../tools/new-shop.php';
require_once __DIR__ . '/fixtures/support_pass.php';

final class InvestigationHttpTest extends TestCase
{
    private static ?array $server = null;
    private static string $slug = '';
    private static string $dir = '';
    private static int $port = 0;
    private static string $secret = '';
    private static ?PDO $db = null;

    public static function setUpBeforeClass(): void
    {
        if (!function_exists('proc_open') || !function_exists('curl_init')) {
            return;
        }
        self::$slug = 'rpos-rca-test-' . bin2hex(random_bytes(3));
        self::$dir = dirname(__DIR__) . '/dev/tenants/' . self::$slug;
        mkdir(self::$dir, 0700, true);
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::$port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        file_put_contents(self::$dir . '/.env', 'BASE_URL=http://127.0.0.1:' . self::$port . '/' . self::$slug . "/\nENV=local\nDB_DRIVER=sqlite\n");
        rpos_new_shop_build(self::$dir . '/pos.sqlite', ['company' => 'RCA Test', 'address' => 'Lipa', 'phone' => '', 'email' => '', 'location' => '',
            'admin_username' => 'manager', 'admin_password_hash' => password_hash('manager-password', PASSWORD_BCRYPT, ['cost' => 4])], dirname(__DIR__));
        $db = new PDO('sqlite:' . self::$dir . '/pos.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $db->exec("UPDATE app_config SET value = 'en-US' WHERE key = 'language_code'");
        $db->exec("UPDATE app_config SET value = 'english' WHERE key = 'language'");
        self::$db = $db;
        self::seed($db);
        $pair = sodium_crypto_sign_keypair();
        self::$secret = base64_encode(sodium_crypto_sign_secretkey($pair));
        file_put_contents(self::$dir . '/support-sso-dev.pub', base64_encode(sodium_crypto_sign_publickey($pair)) . "\n");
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
        foreach (glob(sys_get_temp_dir() . '/rpos-rca-jar-*') ?: [] as $jar) {
            @unlink($jar);
        }
    }

    protected function setUp(): void
    {
        if (self::$server === null) {
            $this->markTestSkipped('needs proc_open and curl');
        }
    }

    /** One case for every check (October 2026, the shop's time); kim (3) and lea (4) ring the sales */
    private static function seed(PDO $db): void
    {
        $row = static function (string $table, array $values) use ($db): void {
            $db->prepare('INSERT INTO ' . $table . ' (' . implode(', ', array_keys($values)) . ') VALUES (' . implode(', ', array_fill(0, count($values), '?')) . ')')->execute(array_values($values));
        };
        $person = static function (int $id, string $first, string $last) use ($row): void {
            $row('people', ['person_id' => $id, 'first_name' => $first, 'last_name' => $last, 'phone_number' => '', 'email' => '', 'address_1' => '', 'address_2' => '', 'city' => '', 'state' => '', 'zip' => '', 'country' => '', 'comments' => '']);
        };
        foreach ([3 => ['Kim', 'Cruz', 'kim'], 4 => ['Lea', 'Reyes', 'lea'], 5 => ['Ivan', 'Santos', 'ivan']] as $id => [$first, $last, $user]) {
            $person($id, $first, $last);
            $row('employees', ['username' => $user, 'password' => password_hash('x', PASSWORD_BCRYPT, ['cost' => 4]), 'person_id' => $id, 'deleted' => 0, 'hash_version' => 2, 'language' => '', 'language_code' => '']);
        }
        foreach ([1 => ['Gauze', 500, 10000, 0], 2 => ['Paracetamol', 300, 200, 0], 3 => ['Pack mistake', 5000, 100, 0], 4 => ['TEMP gloves', 0, 4500, 3], 5 => ['Never sold syrup', 100, 8000, 0], 6 => ['Celecoxib', 2450, 3000, 0], 7 => ['Losartan', 300, 500, 0], 8 => ['Amlodipine', 400, 800, 0], 9 => ['Vitamin C', 200, 500, 0]] as $id => [$name, $cost, $price, $type]) {
            $row('items', ['item_id' => $id, 'name' => $name, 'category' => 'MED', 'description' => '', 'cost_price' => $cost, 'unit_price' => $price, 'allow_alt_description' => 0, 'is_serialized' => 0, 'stock_type' => 0, 'item_type' => $type, 'deleted' => 0]);
        }
        $sale = 100;
        $ring = static function (int $who, string $at, array $lines, int $status = 0, int $type = 0, string $pay = 'Cash') use ($row, &$sale): int {
            $id = ++$sale;
            $row('sales', ['sale_id' => $id, 'sale_time' => $at, 'customer_id' => null, 'employee_id' => $who, 'comment' => '', 'invoice_number' => null, 'sale_status' => $status, 'sale_type' => $type]);
            $total = 0;
            foreach ($lines as $n => [$item, $qty, $price, $cost, $disc]) {
                $row('sales_items', ['sale_id' => $id, 'item_id' => $item, 'line' => $n + 1, 'description' => '', 'serialnumber' => '', 'quantity_purchased' => $qty, 'item_cost_price' => $cost,
                    'item_unit_price' => $price, 'discount' => $disc, 'discount_type' => 0, 'item_location' => 1, 'print_option' => 0]);
                $total += intdiv($qty * $price * (10000 - $disc), 10000000);
            }
            $row('sales_payments', ['sale_id' => $id, 'payment_type' => $pay, 'payment_amount' => $total, 'cash_refund' => 0, 'cash_adjustment' => 0, 'employee_id' => $who, 'payment_time' => $at, 'reference_code' => '']);

            return $id;
        };
        // the everyday sales: 55 each, at 10:00-11:59 on October's days
        for ($i = 0; $i < 55; $i++) {
            foreach ([3, 4] as $who) {
                $ring($who, sprintf('2026-10-%02d %02d:%02d:00', 1 + $i % 20, 10 + ($who - 3), $i % 60), [[1, 1000, 10000, 500, 0]]);
            }
        }
        // below cost: Paracetamol at 2.00 against 3.00; the same with the SC 20%; a cost that is a pack's
        $ring(3, '2026-10-21 10:05:00', [[2, 2000, 200, 300, 0]]);
        $ring(3, '2026-10-21 10:06:00', [[2, 1000, 200, 300, 2000]]);
        $ring(3, '2026-10-21 10:07:00', [[3, 1000, 100, 5000, 0]]);
        // voids: kim voids four of her own, one 45 minutes later, one rung again cheaper at once
        foreach (['2026-10-22 10:00:00' => '2026-10-22 10:45:00', '2026-10-22 11:00:00' => '2026-10-22 11:01:00', '2026-10-23 10:00:00' => '2026-10-23 10:01:00', '2026-10-23 11:00:00' => '2026-10-23 11:01:00'] as $at => $voided) {
            $id = $ring(3, $at, [[1, 3000, 10000, 500, 0]], 2);
            $row('rpos_voids', ['sale_id' => $id, 'was_status' => 0, 'voided_at' => $voided, 'voided_by' => 3, 'machine_id' => null, 'entry_id' => null, 'number' => null]);
        }
        $ring(3, '2026-10-23 11:05:00', [[1, 1000, 10000, 500, 0]]);
        // a sale cancelled with no void record, then a cheaper sale of another item: not rung again
        $ring(3, '2026-10-26 10:50:00', [[5, 2000, 8000, 100, 0]], 2);
        $ring(3, '2026-10-26 10:53:00', [[1, 1000, 10000, 500, 0]]);
        // a return in cash of an item never sold
        $ring(4, '2026-10-24 10:00:00', [[5, -1000, 8000, 100, 0]], 0, 4);
        // one SC ID number, two names
        foreach (['2026-10-25 10:00:00' => 'Juan Dela Cruz', '2026-10-25 10:30:00' => 'Pedro Santos'] as $at => $name) {
            $id = $ring(4, $at, [[1, 1000, 10000, 500, 2000]]);
            $row('rpos_discount_buyers', ['sale_id' => $id, 'code' => 'SC', 'id_number' => '1234-5678', 'name' => $name, 'tin' => '', 'child_name' => '', 'child_birth_date' => '', 'recorded_at' => $at]);
        }
        // Gauze lowered to 50.00 at 09:00, sold at it at 10:30, put back at 12:00
        $row('rpos_activity', ['at' => '2026-10-10 09:00:00', 'person_id' => 3, 'action' => 'item.price', 'what_table' => 'items', 'what_id' => '1', 'summary' => 'Gauze', 'before_json' => '{"unit_price":10000}', 'after_json' => '{"unit_price":5000}']);
        $ring(3, '2026-10-10 10:30:00', [[1, 2000, 5000, 500, 0]]);
        $row('rpos_activity', ['at' => '2026-10-10 12:00:00', 'person_id' => 3, 'action' => 'item.price', 'what_table' => 'items', 'what_id' => '1', 'summary' => 'Gauze', 'before_json' => '{"unit_price":5000}', 'after_json' => '{"unit_price":10000}']);
        // a deletion
        $row('rpos_activity', ['at' => '2026-10-11 09:00:00', 'person_id' => 4, 'action' => 'item.deleted', 'what_table' => 'items', 'what_id' => '9', 'summary' => 'Old cream', 'before_json' => null, 'after_json' => null]);
        // three receivings of one line each by lea on one day
        foreach ([1, 2, 5] as $n => $item) {
            $row('receivings', ['receiving_id' => 50 + $n, 'receiving_time' => sprintf('2026-10-12 %02d:00:00', 8 + $n), 'supplier_id' => null, 'employee_id' => 4, 'comment' => '', 'payment_type' => 'Cash', 'reference' => '']);
            $row('receivings_items', ['receiving_id' => 50 + $n, 'item_id' => $item, 'description' => '', 'serialnumber' => '', 'line' => 1, 'quantity_purchased' => 10000, 'item_cost_price' => 400,
                'item_unit_price' => 9000, 'discount' => 0, 'discount_type' => 0, 'item_location' => 1, 'receiving_quantity' => 1000]);
        }
        // stock cut by hand, no reason
        $row('inventory', ['trans_items' => 1, 'trans_user' => 4, 'trans_date' => '2026-10-13 18:00:00', 'trans_comment' => '', 'trans_location' => 1, 'trans_inventory' => -5000]);
        // the story's case (#135): ivan receives Celecoxib one item at a time in September, with no supplier; kim cuts 400
        // of it by hand at the month's end, after small cuts in July and August
        for ($i = 0; $i < 25; $i++) {
            $id = 200 + $i;
            $row('receivings', ['receiving_id' => $id, 'receiving_time' => sprintf('2026-09-%02d %02d:%02d:00', 1 + intdiv($i, 5), 9 + $i % 5, $i), 'supplier_id' => null, 'employee_id' => 5, 'comment' => '', 'payment_type' => 'Cash', 'reference' => '']);
            $row('receivings_items', ['receiving_id' => $id, 'item_id' => 6, 'description' => '', 'serialnumber' => '', 'line' => 1, 'quantity_purchased' => 10000, 'item_cost_price' => 2450,
                'item_unit_price' => 3000, 'discount' => 0, 'discount_type' => 0, 'item_location' => 1, 'receiving_quantity' => 1000]);
        }
        foreach (['2026-07-15 18:00:00' => [1, -5000, ''], '2026-08-15 18:00:00' => [1, -5000, ''], '2026-09-28 18:00:00' => [6, -400000, 'Lacking']] as $at => [$item, $qty, $why]) {
            $row('inventory', ['trans_items' => $item, 'trans_user' => 3, 'trans_date' => $at, 'trans_comment' => $why, 'trans_location' => 1, 'trans_inventory' => $qty]);
        }
        // late stock-in (#138): Losartan, 10 on hand, sold down to -5 by September 10; ivan receives 20 on September 20
        foreach ([['2026-09-01 08:00:00', 3, 'Manual Edit of Quantity', 10000], ['2026-09-05 10:00:00', 3, 'POS 900', -10000], ['2026-09-10 10:00:00', 3, 'POS 901', -5000], ['2026-09-20 10:00:00', 5, 'RECV 300', 20000]] as [$at, $who, $why, $qty]) {
            $row('inventory', ['trans_items' => 7, 'trans_user' => $who, 'trans_date' => $at, 'trans_comment' => $why, 'trans_location' => 1, 'trans_inventory' => $qty]);
        }
        // a selling gap (#139): Amlodipine sells every day of June to August but for July 10-30, its stock at zero from
        // July 9; Vitamin C keeps the shop open; ivan receives Amlodipine on July 25
        for ($t = strtotime('2026-06-01'); $t <= strtotime('2026-08-31'); $t += 86400) {
            $day = date('Y-m-d', $t);
            $ring(4, $day . ' 10:15:00', [[9, 1000, 500, 200, 0]]);
            if ($day <= '2026-07-09' || $day >= '2026-07-31') {
                $ring(4, $day . ' 10:20:00', [[8, 1000, 800, 400, 0]]);
            }
        }
        $row('inventory', ['trans_items' => 8, 'trans_user' => 4, 'trans_date' => '2026-06-01 08:00:00', 'trans_comment' => 'Manual Edit of Quantity', 'trans_location' => 1, 'trans_inventory' => 39000]);
        $row('inventory', ['trans_items' => 8, 'trans_user' => 4, 'trans_date' => '2026-07-09 10:20:00', 'trans_comment' => 'POS 950', 'trans_location' => 1, 'trans_inventory' => -39000]);
        $row('inventory', ['trans_items' => 8, 'trans_user' => 5, 'trans_date' => '2026-07-25 10:00:00', 'trans_comment' => 'RECV 400', 'trans_location' => 1, 'trans_inventory' => 50000]);
        $row('receivings', ['receiving_id' => 400, 'receiving_time' => '2026-07-25 10:00:00', 'supplier_id' => null, 'employee_id' => 5, 'comment' => '', 'payment_type' => 'Cash', 'reference' => '']);
        $row('receivings_items', ['receiving_id' => 400, 'item_id' => 8, 'description' => '', 'serialnumber' => '', 'line' => 1, 'quantity_purchased' => 50000, 'item_cost_price' => 400,
            'item_unit_price' => 800, 'discount' => 0, 'discount_type' => 0, 'item_location' => 1, 'receiving_quantity' => 1000]);
        $row('receivings', ['receiving_id' => 300, 'receiving_time' => '2026-09-20 10:00:00', 'supplier_id' => null, 'employee_id' => 5, 'comment' => '', 'payment_type' => 'Cash', 'reference' => '']);
        $row('receivings_items', ['receiving_id' => 300, 'item_id' => 7, 'description' => '', 'serialnumber' => '', 'line' => 1, 'quantity_purchased' => 20000, 'item_cost_price' => 300,
            'item_unit_price' => 500, 'discount' => 0, 'discount_type' => 0, 'item_location' => 1, 'receiving_quantity' => 1000]);
        // a cash count ₱150.00 short
        $row('cash_up', ['cashup_id' => 7, 'open_date' => '2026-10-14 08:00:00', 'close_date' => '2026-10-14 20:00:00', 'open_amount_cash' => 100000, 'transfer_amount_cash' => 0, 'note' => 0,
            'closed_amount_cash' => 145000, 'closed_amount_card' => 0, 'closed_amount_check' => 0, 'closed_amount_total' => 45000, 'description' => '', 'open_employee_id' => 3, 'close_employee_id' => 3, 'deleted' => 0, 'closed_amount_due' => 0]);
        // the drawer should hold 1,600.00 (1,000.00 opening cash + the day's 600.00 in cash sales); counted 1,450.00, as a
        // closing writes it (the count is the closed cash too)
        $row('rpos_cash_counts', ['cashup_id' => 7, 'denominations' => '{}', 'counted' => 145000, 'employee_id' => 3, 'counted_at' => '2026-10-14 20:00:00']);
        // a sale at 03:00, an hour the shop never sells at
        $ring(4, '2026-10-15 03:10:00', [[1, 1000, 10000, 500, 0]]);
        // a temporary item
        $ring(3, '2026-10-16 10:20:00', [[4, 1000, 4500, 0, 0]]);
        // a sale suspended at the start of the month and never finished
        $ring(4, '2026-10-01 10:30:00', [[1, 5000, 10000, 500, 0]], 1);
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

    private static function jar(): string
    {
        return sys_get_temp_dir() . '/rpos-rca-jar-' . bin2hex(random_bytes(4));
    }

    /** Signed in as Radiance support with a fresh pass (core/SupportPass, the shop's dev key): [jar, CSRF token] */
    private static function support(): array
    {
        $claims = ['v' => 1, 'aud' => 'rpos-support', 'shop' => self::$slug, 'email' => 'villenabassi@gmail.com', 'name' => 'Bassi', 'iat' => time(), 'exp' => time() + 60, 'nonce' => bin2hex(random_bytes(16))];
        $body = SupportPass::b64url_encode((string) json_encode($claims));
        $pass = $body . '.' . SupportPass::b64url_encode(sodium_crypto_sign_detached(SupportPass::CONTEXT . $body, (string) base64_decode(self::$secret)));
        $jar = self::jar();
        [$status] = rpos_test_support_post('http://127.0.0.1:' . self::$port . '/' . self::$slug . '/', $jar, $pass);
        TestCase::assertSame(302, $status, 'the pass signs in');
        [, , $page] = self::request($jar, 'GET', 'home');
        preg_match('/<meta name="csrf-token" content="([0-9a-f]+)"/', $page, $m);

        return [$jar, $m[1] ?? ''];
    }

    private static function sign_in(string $username, string $password): string
    {
        $jar = self::jar();
        [, , $page] = self::request($jar, 'GET', 'login');
        preg_match('/name="csrf_token" value="([0-9a-f]+)"/', $page, $m);
        self::request($jar, 'POST', 'login/submit', ['username' => $username, 'password' => $password, 'csrf_token' => $m[1] ?? '']);

        return $jar;
    }

    /** A section's HTML, as the page asks for it */
    private static function section(string $jar, string $check, string $query = 'range=all'): string
    {
        [$status, , $html] = self::request($jar, 'GET', 'investigation/section/' . $check . '?' . $query, [], true);
        TestCase::assertSame(200, $status, $check);

        return html_entity_decode($html, ENT_QUOTES);
    }

    // =========================================================================================================

    public function test_only_radiance_supports_own_session_has_it(): void
    {
        $manager = self::sign_in('manager', 'manager-password');
        [, , $home] = self::request($manager, 'GET', 'home');
        $this->assertStringNotContainsString('/investigation"', $home, "not on the shop's own menu");
        $this->assertSame(404, self::request($manager, 'GET', 'investigation')[0]);
        $this->assertSame(404, self::request($manager, 'GET', 'investigation/section/voids', [], true)[0]);

        [$jar, $csrf] = self::support();
        [, , $home] = self::request($jar, 'GET', 'home');
        $this->assertMatchesRegularExpression('#href="[^"]*/investigation"#', $home, "on Radiance support's menu");
        [$status, , $page] = self::request($jar, 'GET', 'investigation');
        $this->assertSame(200, $status);
        $this->assertStringContainsString('Investigation (RCA)', $page);
        $this->assertMatchesRegularExpression('#hx-get="[^"]*/investigation/section/scorecard\?range=all" hx-trigger="load"#', $page);
        foreach (Investigation_checks_list::CHECKS as $check) {
            $this->assertStringContainsString('data-rpos-rca-check="' . $check . '"', $page, $check);
        }
        $this->assertSame(404, self::request($jar, 'GET', 'investigation/section/nope', [], true)[0]);

        // nothing written by any of it
        $before = (int) self::$db->query('SELECT COUNT(*) FROM rpos_activity')->fetchColumn();
        foreach (array_merge(['scorecard'], Investigation_checks_list::CHECKS) as $check) {
            self::section($jar, $check);
        }
        $this->assertSame($before, (int) self::$db->query('SELECT COUNT(*) FROM rpos_activity')->fetchColumn());

        // while viewing the shop as an employee (#130): not there
        self::request($jar, 'POST', 'sso/view_as/3', ['csrf_token' => $csrf], true);
        $this->assertSame(404, self::request($jar, 'GET', 'investigation')[0]);
        self::request($jar, 'POST', 'sso/stop_view', ['csrf_token' => $csrf], true);
        $this->assertSame(200, self::request($jar, 'GET', 'investigation')[0]);
    }

    public function test_each_check_finds_its_case(): void
    {
        [$jar] = self::support();
        $below = self::section($jar, 'below_cost');
        $this->assertStringContainsString('Paracetamol', $below);
        $this->assertStringContainsString('Counted apart: SC/PWD 20% 1 · a cost that looks wrong 1.', $below);
        $this->assertStringNotContainsString('Pack mistake', $below, 'a wrong cost is not a loss');
        $this->assertStringContainsString('Loss ₱2.00', $below, '2 x (3.00 - 2.00)');

        $split = self::section($jar, 'split_receivings');
        $this->assertSame(1, preg_match('#<tr[^>]*>(?:(?!</tr>).)*Lea Reyes(?:(?!</tr>).)*</tr>#s', $split, $lea_day));
        $this->assertSame(3, substr_count($lea_day[0], '>RECV '), "lea's three receivings, each a link");
        $this->assertSame(5, substr_count($split, '>Ivan Santos</td>'), "ivan's five days");
        $this->assertStringContainsString("Most are Ivan Santos's (5 of the 6 shown).", $split, 'Sinag says whose most (#147)');
        // #198: lea's three within two hours, one sitting; ivan's one item at a time five days in a row
        $this->assertStringContainsString('<td data-label="Sitting">one sitting (120 min)</td>', $lea_day[0]);
        $this->assertSame(5, substr_count($split, '<td data-label="Sitting">spread over 5 days</td>'));
        $this->assertStringContainsString('In one sitting: 1, spread over the day: 0, spread over days in a row: 5.', $split);

        $voids = self::section($jar, 'voids');
        $this->assertSame(4, substr_count($voids, '>same person<'));
        $this->assertSame(1, substr_count($voids, '>late<'));
        $this->assertSame(1, substr_count($voids, '>rung again cheaper<'), 'only the one with the same item');
        $this->assertSame(1, substr_count($voids, '>no record of who or when<'));

        $returns = self::section($jar, 'returns');
        $this->assertStringContainsString('Never sold syrup', $returns);
        $this->assertStringContainsString('>no sale before<', $returns);
        $this->assertStringContainsString('>cash<', $returns);

        $ids = self::section($jar, 'scpwd_ids');
        $this->assertStringContainsString('12345678', $ids, 'compared without its dash');
        $this->assertStringContainsString('>many names<', $ids);

        $prices = self::section($jar, 'price_changes');
        $this->assertStringContainsString('Gauze', $prices);
        $this->assertMatchesRegularExpression('#<td[^>]*class="is-num"[^>]*>1</td>\s*</tr>#', $prices, 'one line sold at the lowered price');

        $stock = self::section($jar, 'stock_adjustments');
        $this->assertStringContainsString('>no reason<', $stock);
        $this->assertStringContainsString('₱25.00', $stock, '5 at 5.00');

        $cash = self::section($jar, 'cash_shifts');
        $this->assertStringContainsString('-₱150.00', $cash);
        $this->assertStringContainsString('Kim Cruz: Short 1 of 1 shifts', $cash);

        $hours = self::section($jar, 'off_hours');
        $this->assertStringContainsString('03:00', $hours);
        $this->assertSame(1, substr_count($hours, 'sales/receipt/'));

        $this->assertStringContainsString('TEMP gloves', self::section($jar, 'temporary_items'));
        // late stock-in (#138): Losartan received 10 days after it went below zero, 5 sold before it came in
        $late = self::section($jar, 'late_receivings');
        $this->assertMatchesRegularExpression('#>RECV 300</a></td><td data-label="Person">Ivan Santos</td><td data-label="Item">Losartan</td><td[^>]*>20</td><td[^>]*>5</td><td[^>]*>₱15.00</td><td[^>]*>10</td>#', $late);
        $this->assertStringContainsString('Ivan Santos: late on 1 of 2 lines (50%), 10 days at the median, 10 at most; ₱15.00 sold before received', $late);
        // a selling gap (#139): Amlodipine, 21 days without a sale at zero stock, received by ivan in the middle of it
        $gaps = self::section($jar, 'selling_gaps');
        $this->assertMatchesRegularExpression('#<td data-label="Item">Amlodipine</td><td data-label="Last sale">07/09/2026</td><td data-label="Next sale">07/31/2026</td><td[^>]*>21</td>#', $gaps);
        $this->assertStringContainsString('>RECV 400</a>', $gaps);
        $this->assertStringContainsString('>zero stock<', $gaps);
        $this->assertStringNotContainsString('Vitamin C', $gaps, 'a steady seller with no gap');
        // receivings with no supplier or DR number (#141), by person and month
        $unpapered = self::section($jar, 'unpapered_receivings');
        $this->assertMatchesRegularExpression('#>09/2026</td><td data-label="Person">Ivan Santos</td><td[^>]*>26</td><td[^>]*>26</td><td[^>]*>26</td>#', $unpapered);
        $this->assertMatchesRegularExpression('#>10/2026</td><td data-label="Person">Lea Reyes</td><td[^>]*>3</td>#', $unpapered);
        $this->assertSame(1, substr_count(self::section($jar, 'suspended'), 'sales/receipt/'));
        $this->assertStringContainsString('Old cream', self::section($jar, 'sensitive'));

        // a range with none of it
        $this->assertStringContainsString('Nothing to review here in this range.', self::section($jar, 'voids', 'range=custom&from=2025-01-01&to=2025-01-31'));
    }

    public function test_the_person_with_the_voids_stands_out_against_the_median(): void
    {
        [$jar] = self::support();
        $card = self::section($jar, 'scorecard');
        $this->assertStringContainsString('Shop median', $card);
        preg_match('#<tr data-rpos-rca-person="3">(.*?)</tr>#s', $card, $kim);
        preg_match('#<tr data-rpos-rca-person="4">(.*?)</tr>#s', $card, $lea);
        $this->assertNotEmpty($kim[1] ?? '');
        $this->assertMatchesRegularExpression('#<td class="is-num is-marked" data-label="Voids /100">#', $kim[1], "kim's voids: twice the median and more");
        $this->assertDoesNotMatchRegularExpression('#is-marked" data-label="Voids /100"#', $lea[1] ?? '');
        $this->assertMatchesRegularExpression('#<td class="is-num is-marked" data-label="Split receiving days">\d+</td>#', $lea[1] ?? '');
        $this->assertLessThan(strpos($card, 'data-rpos-rca-person="4"'), strpos($card, 'data-rpos-rca-person="3"') ?: PHP_INT_MAX, 'the most marks first');
        // a range with nothing of a person's still lists them (owner: "why can't i see the inventory admin from jvm")
        $short = self::section($jar, 'scorecard', 'range=custom&from=2026-09-01&to=2026-09-30');
        $this->assertMatchesRegularExpression('#data-rpos-rca-person="4">\s*<th scope="row">Lea Reyes <small class="rpos-rca-idle">no records in this range</small>#', $short);
        $this->assertStringNotContainsString('data-rpos-rca-person="1"', $short, 'never super');
    }

    /**
     * #185 (owner, 2026-10-31: "again long form sabe ko dapat na next next ito"): the sections are steps, the story
     * first: a rail of every one to jump to (the old #rpos-rca-... links), Back / Next with their icons, "1 of N", and a
     * check asked for only when its step is shown (a hidden one would count as "revealed")
     */
    public function test_the_sections_are_steps_with_back_and_next(): void
    {
        [$jar] = self::support();
        [, , $page] = self::request($jar, 'GET', 'investigation');
        $steps = substr_count($page, ' data-rpos-rca-step tabindex="-1"');
        $this->assertGreaterThanOrEqual(2 + count(Investigation_checks_list::CHECKS), $steps, 'the story, the scorecard, every check');
        $this->assertStringContainsString('data-rpos-rca-steps data-rpos-rca-of="%1 of %2"', $page);
        $this->assertStringContainsString('<a href="#rpos-rca-story" data-rpos-rca-nav="story"><span class="rpos-rca-nav-n" aria-hidden="true">1</span>', $page);
        $this->assertStringContainsString('<a href="#rpos-rca-scorecard" data-rpos-rca-nav="scorecard"><span class="rpos-rca-nav-n" aria-hidden="true">2</span>', $page);
        $this->assertSame($steps, substr_count($page, ' data-rpos-rca-nav="'), 'every step on the rail');
        $this->assertStringContainsString('>1 of ' . $steps . '<', $page);
        $this->assertStringContainsString('<span class="glyphicon glyphicon-arrow-left rpos-icon" aria-hidden="true"></span>Back', $page);
        $this->assertStringContainsString('<span class="glyphicon glyphicon-arrow-right rpos-icon" aria-hidden="true"></span>Next', $page);
        foreach (Investigation_checks_list::CHECKS as $check) {
            $this->assertMatchesRegularExpression('#id="rpos-rca-' . $check . '" data-rpos-rca-check="' . $check . '" hx-get="[^"]+" hx-trigger="rpos-rca-show once" hx-swap="innerHTML" data-rpos-rca-step#', $page, $check);
        }
        $this->assertStringNotContainsString('hx-trigger="revealed"', $page);
        $this->assertStringContainsString('js/rpos-investigation.js', $page);
        // the range and the person stay above the steps
        $this->assertLessThan(strpos($page, 'data-rpos-rca-steps'), strpos($page, 'data-rpos-rca-filters'));
    }

    public function test_sinag_explains_each_check_and_one_person_can_be_asked(): void
    {
        // #147 (owner, 2026-10-28: "per section kekwento ni sinag ano yung issue, pano nangyare yon, known bug ba sya,
        // pano aayusing") and #148 ("add filter by branch or by employee.")
        [$jar] = self::support();
        [, , $page] = self::request($jar, 'GET', 'investigation?range=all');
        $this->assertMatchesRegularExpression('#<select name="person"[^>]*>\s*<option value="0">Everyone</option>#', $page);
        $this->assertStringContainsString('<option value="3">Kim Cruz</option>', $page);
        $this->assertStringNotContainsString('<option value="1">', $page, 'never support');
        $this->assertStringContainsString('<a href="#rpos-rca-voids" data-rpos-rca-nav="voids">', $page, 'a section to jump to');

        $voids = self::section($jar, 'voids');
        foreach (['What I found', 'How it happens', 'Is it a bug?', 'How to fix it'] as $part) {
            $this->assertStringContainsString('<dt>' . $part . '</dt>', $voids);
        }
        $this->assertMatchesRegularExpression('#<dd>I found \d+ here\.#', $voids);
        $this->assertStringContainsString('have no record of who cancelled them or when: they were cancelled before Radiance POS V3 kept that record', $voids, 'the known limit said plainly');
        $this->assertStringContainsString('Give the right to void only to a supervisor', $voids);
        $this->assertMatchesRegularExpression('#<details class="rpos-rca-records"( open)?>\s*<summary>Show the records \(\d+\)</summary>#', $voids, 'the records folded under it');
        $below = self::section($jar, 'below_cost');
        $this->assertStringContainsString('have a cost that looks like a pack\'s', $below);
        $papers = self::section($jar, 'supplier_papers');
        $this->assertStringNotContainsString('What I found', $papers, 'nothing found: one line, no box');

        // one person: their records only; the scorecard stays everyone's, theirs marked
        $kim = self::section($jar, 'voids', 'range=all&person=3');
        $lea = self::section($jar, 'voids', 'range=all&person=4');
        $this->assertStringContainsString('Kim Cruz', $kim);
        $this->assertStringNotContainsString('Kim Cruz', $lea);
        $card = self::section($jar, 'scorecard', 'range=all&person=4');
        $this->assertStringContainsString('<tr data-rpos-rca-person="4" class="is-focus">', $card);
        $this->assertStringContainsString('<tr data-rpos-rca-person="3">', $card, 'the others still there to compare');
        $this->assertSame(self::section($jar, 'voids', 'range=all&person=999'), self::section($jar, 'voids'), 'someone not of the shop: everyone');
    }

    public function test_the_story_tells_what_the_records_show_in_order(): void
    {
        // #135 (owner, 2026-10-28: "sa RCA Pipeline gawen itong parang kwento.")
        [$jar] = self::support();
        [, , $page] = self::request($jar, 'GET', 'investigation');
        $this->assertMatchesRegularExpression('#id="rpos-rca-story" hx-get="[^"]*/investigation/section/story\?range=all" hx-trigger="load"#', $page, 'first on the page');
        $story = preg_replace('/\s+/', ' ', strip_tags(self::section($jar, 'story')));
        $this->assertStringContainsString('RCA Test has ', $story);
        // in order: September, then October
        $this->assertLessThan(strpos($story, 'October 2026'), strpos($story, 'September 2026'));
        $this->assertStringContainsString('Ivan Santos begins receiving stock.', $story);
        $this->assertStringContainsString('Ivan Santos makes 26 receivings this month, and 26 of them have one item only; on September 1, 2026 alone there are 5.', $story);
        $this->assertStringContainsString('Stock is cut by hand 1 times, worth ₱9,800.00 at cost, against ₱25.00 in a usual month; most of it by Kim Cruz. The largest: Celecoxib.', $story);
        $this->assertStringContainsString('The reasons written most: "Lacking".', $story);
        $this->assertStringContainsString('Within 90 days of Ivan Santos receiving them, others cut by hand ₱9,800.00 of the very items Ivan Santos received (1 of the 3 items Ivan Santos received).', $story);
        // no receiving in this shop names a supplier: said once, for the shop, not pinned on ivan
        $this->assertStringContainsString("30 of the shop's 30 receivings name no supplier", $story);
        $this->assertStringNotContainsString("of Ivan Santos's 26 receivings name no supplier", $story);
        $this->assertStringContainsString('Name the supplier on every receiving', $story);
        $this->assertMatchesRegularExpression('#Kim Cruz voids [\d.]+ sales in every 100, where the shop\'s usual is [\d.]+\.#', $story);
        $this->assertStringContainsString('1 SC/PWD ID numbers were used under more than one name.', $story);
        $this->assertStringContainsString("Match Ivan Santos's receivings with the suppliers' delivery receipts and invoices for those dates.", $story);
        $this->assertStringContainsString('Count again, on the shelf, the items with the largest cuts: Celecoxib.', $story);
        $this->assertStringContainsString('Ask for a reason on every stock cut: 3 of the 4 had none.', $story);
        $this->assertStringContainsString('never a finding of guilt', $story);
        // in Tagalog too
        self::$db->exec("UPDATE app_config SET value = 'tl-PH' WHERE key = 'language_code'");
        try {
            [$tl] = self::support();
            $kwento = preg_replace('/\s+/', ' ', strip_tags(self::section($tl, 'story')));
            $this->assertStringContainsString('Ang kwento', $kwento);
            $this->assertStringContainsString('Setyembre 2026', $kwento);
            $this->assertStringContainsString('Nagsimulang mag-receive ng stock si Ivan Santos.', $kwento);
            $this->assertStringContainsString('Binawasan nang mano-mano ang stock nang 1 beses', $kwento);
        } finally {
            self::$db->exec("UPDATE app_config SET value = 'en-US' WHERE key = 'language_code'");
        }
    }

    /**
     * #198: the DR lines card (a DR seeded here, taken out after): a line stocked in late, one partly, one never; who
     * keyed them and their value at the DR's price; Sinag's word; one person's; in Tagalog. Then an NTE takes its lines,
     * the receivings no supplier's paper shows and the receivings with no DR number, in both languages.
     */
    public function test_dr_lines_and_the_nte_takes_the_new_checks(): void
    {
        [$jar, $csrf] = self::support();
        $empty = self::section($jar, 'dr_lines');
        $this->assertStringContainsString('Nothing to review here in this range.', $empty);
        $this->assertStringContainsString('Load the suppliers\' DRs with Upload DR', $empty, 'no DR yet: where they come from');
        $db = self::$db;
        $row = static function (string $table, array $values) use ($db): void {
            $db->prepare('INSERT INTO ' . $table . ' (' . implode(', ', array_keys($values)) . ') VALUES (' . implode(', ', array_fill(0, count($values), '?')) . ')')->execute(array_values($values));
        };
        try {
            $row('people', ['person_id' => 30, 'first_name' => 'Norte', 'last_name' => 'Sales', 'phone_number' => '', 'email' => '', 'address_1' => '', 'address_2' => '', 'city' => '', 'state' => '', 'zip' => '', 'country' => '', 'comments' => '']);
            $row('suppliers', ['person_id' => 30, 'company_name' => 'Norte Pharma Corp', 'agency_name' => '', 'account_number' => null, 'deleted' => 0, 'category' => 0]);
            foreach ([20 => 'Cefalexin', 21 => 'Mefenamic acid', 22 => 'Salbutamol'] as $id => $name) {
                $row('items', ['item_id' => $id, 'name' => $name, 'category' => 'MED', 'description' => '', 'cost_price' => 300, 'unit_price' => 600, 'allow_alt_description' => 0, 'is_serialized' => 0, 'stock_type' => 0, 'item_type' => 0, 'deleted' => 0]);
            }
            // DR 163001 of May 4: 1 box of 10 at 50.00, 2 boxes of 10 at 30.00, 1 box of 10 at 40.00
            $row('rpos_receiving_drafts', ['draft_id' => 9001, 'status' => 'historical', 'location_id' => 1, 'supplier_id' => 30, 'dr_no' => '163001', 'ref_key' => '163001', 'dr_date' => '2026-05-04']);
            foreach ([[900101, 20, 1000, 5000], [900102, 21, 2000, 3000], [900103, 22, 1000, 4000]] as $n => [$line, $item, $boxes, $price]) {
                $row('rpos_receiving_draft_lines', ['line_id' => $line, 'draft_id' => 9001, 'page' => 1, 'line' => $n + 1, 'dr_text' => 'LINE ' . ($n + 1), 'dr_qty' => $boxes, 'item_id' => $item,
                    'pack_factor' => 10000, 'qty_here' => $boxes, 'price' => $price, 'amount' => $boxes * $price / 1000]);
            }
            // kim: the Cefalexin 8 days after, 8 of the 20 Mefenamic the day after; nothing of the Salbutamol
            foreach ([[720, '2026-05-12 10:00:00', 20, 10000, 400], [721, '2026-05-05 09:00:00', 21, 8000, 300]] as [$id, $at, $item, $qty, $cost]) {
                $row('receivings', ['receiving_id' => $id, 'receiving_time' => $at, 'supplier_id' => 30, 'employee_id' => 3, 'comment' => '', 'payment_type' => 'Cash', 'reference' => '']);
                $row('receivings_items', ['receiving_id' => $id, 'item_id' => $item, 'description' => '', 'serialnumber' => '', 'line' => 1, 'quantity_purchased' => $qty, 'item_cost_price' => $cost,
                    'item_unit_price' => 600, 'discount' => 0, 'discount_type' => 0, 'item_location' => 1, 'receiving_quantity' => 1000]);
            }
            // the DR filed as a supplier's paper: May's receivings are checked against the papers
            $row('rpos_supplier_papers', ['kind' => 'dr', 'supplier_id' => 30, 'reference' => '163001', 'ref_key' => '163001', 'paper_date' => '2026-05-04', 'total' => 99900, 'added_by' => 2, 'added_at' => '2026-05-04 12:00:00']);

            $card = self::section($jar, 'dr_lines');
            $this->assertStringContainsString('DR lines not stocked in / stocked late', $card);
            $this->assertStringContainsString('3 DR lines checked: 0 on time, 1 late, 0 late with the rest added back, 0 never received but added back, 1 partly received, 1 never received', $card);
            $this->assertStringContainsString("never stocked in: ₱76.00 at the DR's price", $card);
            $this->assertStringContainsString("Kim Cruz: keyed 2 lines worth ₱74.00 at the DR's price, 1 of them late (₱50.00); 4.5 days after the DR at the median, 8 at most", $card);
            $this->assertStringContainsString("<dd>I found 3 here. Most are Kim Cruz's (2 of the 3 shown).", $card, "Sinag's word");
            $this->assertStringContainsString('Receive each delivery the day it comes', $card);
            // the largest not stocked in first: never, partly, then late
            $this->assertMatchesRegularExpression('#Salbutamol.*?<td data-label="What happened">never received</td>.*?Mefenamic acid.*?<td data-label="What happened">partly received</td>.*?Cefalexin.*?<td data-label="What happened">late \(8 days\)</td><td data-label="Receivings"><a [^>]*>RECV 720</a></td><td data-label="Keyed by">Kim Cruz</td>#s', $card);
            $this->assertMatchesRegularExpression('#<td data-label="Item">Mefenamic acid</td><td[^>]*>20</td><td[^>]*>8</td><td[^>]*>0</td><td[^>]*>₱36.00</td>#', $card, 'on the DR, received, added back, not stocked in');
            $this->assertStringContainsString('Nothing to review here in this range.', self::section($jar, 'dr_lines', 'range=all&person=4'), 'lea keyed none of them');
            self::$db->exec("UPDATE app_config SET value = 'tl-PH' WHERE key = 'language_code'");
            try {
                [$tl] = self::support();
                $kard = self::section($tl, 'dr_lines');
                $this->assertStringContainsString('Mga linya ng DR na hindi na-stock-in / huling na-stock-in', $kard);
                $this->assertStringContainsString('<td data-label="Nangyari">huli (8 araw)</td>', $kard);
                $this->assertStringContainsString('<td data-label="Nangyari">hindi kailanman na-receive</td>', $kard);
            } finally {
                self::$db->exec("UPDATE app_config SET value = 'en-US' WHERE key = 'language_code'");
            }

            // kim's NTE: her two DR lines, her receivings with no paper, her month of receivings with no DR number
            [$keys, $page] = self::nte_keys($jar, 3);
            $this->assertSame(['dr_lines:900102', 'dr_lines:900101'], $keys['dr_lines'] ?? [], "the line never received is no one's act");
            $this->assertEqualsCanonicalizing(['supplier_papers:720', 'supplier_papers:721'], $keys['supplier_papers'] ?? []);
            $this->assertSame(['unpapered_receivings:2026-05'], $keys['unpapered_receivings'] ?? []);
            $this->assertStringContainsString('Receivings no supplier paper shows <span>(2)</span>', $page);
            $post = ['csrf_token' => $csrf, 'range' => 'all', 'lang' => 'en', 'notice_date' => '2026-06-01', 'to_name' => 'Kim Cruz', 'position' => 'Receiver', 'subject' => 'Deliveries not stocked in',
                'ground' => 'Gross and habitual neglect of duties (Labor Code Art. 297 [b])', 'days' => '5', 'signer' => 'Ana Lim', 'signer_position' => 'Owner', 'extra' => '',
                'facts' => ['dr_lines:900101', 'dr_lines:900102', 'supplier_papers:720', 'unpapered_receivings:2026-05'], 'as' => 'print'];
            [$status, , $html] = self::request($jar, 'POST', 'nte/make/3', $post);
            $html = html_entity_decode($html, ENT_QUOTES);
            $this->assertSame(200, $status);
            $this->assertStringContainsString('DR 163001 of Norte Pharma Corp, dated May 4, 2026, lists Cefalexin (10) for the branch; you stocked in 10 of it in RECV 720, 8 days after the DR date.', $html);
            $this->assertStringContainsString("lists Mefenamic acid (20) for the branch; you stocked in 8 of it in RECV 721, 1 day after the DR date; 12 of it (₱36.00 at the DR price) was never stocked in.", $html);
            $this->assertStringContainsString('you saved RECV 720, worth ₱40.00 at cost, from Norte Pharma Corp, with no DR / invoice number; no supplier paper the owner filed (DR or statement) shows this delivery.', $html);
            $this->assertStringContainsString('In May 2026, of your 2 receivings, 2 had no DR / invoice number.', $html);
            $this->assertSame(4, substr_count($html, '<li>'), 'the four records');
            [$status, , $html] = self::request($jar, 'POST', 'nte/make/3', ['lang' => 'tl'] + $post);
            $html = html_entity_decode($html, ENT_QUOTES);
            $this->assertSame(200, $status);
            $this->assertStringContainsString('Nakalista sa DR 163001 ng Norte Pharma Corp, na may petsang Mayo 4, 2026, ang Cefalexin (10) para sa branch; 10 nito ang na-stock-in mo sa RECV 720, 8 araw matapos ang petsa ng DR.', $html);
            $this->assertStringContainsString('nag-save ka ng RECV 720 na nagkakahalaga ng ₱40.00 sa cost, mula sa Norte Pharma Corp, nang walang numero ng DR / invoice;', $html);
            $this->assertStringContainsString('Noong Mayo 2026, sa 2 mong receiving, 2 ang walang numero ng DR / invoice.', $html);
        } finally {
            foreach (['DELETE FROM rpos_receiving_draft_lines WHERE draft_id = 9001', 'DELETE FROM rpos_receiving_drafts WHERE draft_id = 9001', 'DELETE FROM receivings_items WHERE receiving_id IN (720, 721)',
                'DELETE FROM receivings WHERE receiving_id IN (720, 721)', "DELETE FROM rpos_supplier_papers WHERE reference = '163001'", 'DELETE FROM items WHERE item_id IN (20, 21, 22)',
                'DELETE FROM suppliers WHERE person_id = 30', 'DELETE FROM people WHERE person_id = 30'] as $sql) {
                $db->exec($sql);
            }
        }
    }

    // ================================================================================================ the NTE (#132)

    /** kim's records' keys in her NTE form, by check */
    private static function nte_keys(string $jar, int $person): array
    {
        [$status, , $page] = self::request($jar, 'GET', 'nte/person/' . $person . '?range=all');
        TestCase::assertSame(200, $status);
        preg_match_all('#name="facts\[\]" value="([a-z_]+):([^"]+)"#', $page, $m, PREG_SET_ORDER);
        $keys = [];
        foreach ($m as [, $check, $id]) {
            $keys[$check][] = $check . ':' . $id;
        }

        return [$keys, html_entity_decode($page, ENT_QUOTES)];
    }

    public function test_an_nte_from_a_persons_own_records(): void
    {
        [$jar, $csrf] = self::support();
        [$keys, $page] = self::nte_keys($jar, 3);
        $this->assertStringContainsString('Notice to Explain (NTE)', $page);
        $this->assertStringContainsString('For Kim Cruz', strip_tags($page));
        $this->assertCount(5, $keys['voids'] ?? [], 'her four voids and the one cancelled without a record');
        $this->assertCount(1, $keys['below_cost'] ?? [], 'the line below cost, not the SC/PWD one nor the wrong cost');
        $this->assertArrayHasKey('cash_shifts', $keys);
        $this->assertArrayHasKey('temporary_items', $keys);
        $this->assertArrayNotHasKey('returns', $keys, "lea's return is not kim's");
        $this->assertStringNotContainsString('Never sold syrup', $page);
        // Select all, and one box per group that ticks its findings (owner, 2026-10-28: "add a select all"); neither is sent
        $this->assertSame(1, substr_count($page, '<input type="checkbox" data-rpos-nte-all>'));
        $this->assertSame(count($keys), substr_count($page, '<input type="checkbox" data-rpos-nte-group-all '), 'a box in each group\'s heading');
        $this->assertStringContainsString('Select all findings', $page);
        $this->assertDoesNotMatchRegularExpression('#<input type="checkbox" name="[^"]*" data-rpos-nte-(all|group-all)#', $page);

        // the notice, in Tagalog, from two of her records; a record of someone else sent along is not taken
        $lea = self::nte_keys($jar, 4)[0];
        $post = ['csrf_token' => $csrf, 'range' => 'all', 'lang' => 'tl', 'notice_date' => '2026-10-28', 'to_name' => 'Kim Cruz', 'position' => 'Kahera',
            'subject' => 'Mga void at lugi sa cost', 'ground' => 'Pandaraya o sadyang paglabag sa tiwala ng employer (Labor Code Art. 297 [c])',
            'days' => '5', 'signer' => 'Ana Lim', 'signer_position' => 'May-ari', 'extra' => 'May nawawalang ₱500 sa kaha noong Oktubre 20.',
            'facts' => [$keys['below_cost'][0], $keys['voids'][0], $lea['returns'][0]], 'as' => 'print'];
        $activity = (int) self::$db->query("SELECT COUNT(*) FROM rpos_activity WHERE action = 'nte.made'")->fetchColumn();
        [$status, , $html] = self::request($jar, 'POST', 'nte/make/3', $post);
        $html = html_entity_decode($html, ENT_QUOTES);
        $this->assertSame(200, $status);
        $this->assertStringContainsString('NOTICE TO EXPLAIN (ABISO NA MAGPALIWANAG)', $html);
        $this->assertStringContainsString('Oktubre 28, 2026', $html);
        $this->assertStringContainsString('Kim Cruz, Kahera', $html);
        $this->assertStringContainsString('naibenta mo ang Paracetamol (2) sa ₱2.00 bawat isa, mas mababa sa cost nitong ₱3.00; lugi na ₱2.00.', $html);
        $this->assertMatchesRegularExpression('#na-void ang benta POS \d+ na ni-ring mo#', $html);
        $this->assertStringNotContainsString('Never sold syrup', $html, "a record that is not hers is not in her notice");
        $this->assertStringContainsString('May nawawalang ₱500 sa kaha noong Oktubre 20.', $html, 'the facts written in');
        $this->assertStringContainsString('maaaring paglabag sa: Pandaraya o sadyang paglabag sa tiwala ng employer (Labor Code Art. 297 [c])', $html);
        $this->assertStringContainsString('sa loob ng lima (5) araw mula sa pagkatanggap mo ng abisong ito', $html);
        $this->assertStringContainsString('May karapatan kang marinig', $html);
        $this->assertStringContainsString('hindi pa pasya o paghatol', $html);
        $this->assertStringNotContainsString('preventive suspension', $html, 'none unless asked');
        $this->assertStringContainsString('Ana Lim', $html);
        $this->assertSame(3, substr_count($html, '<li>'), 'two records and one fact written in');
        $this->assertSame($activity + 1, (int) self::$db->query("SELECT COUNT(*) FROM rpos_activity WHERE action = 'nte.made'")->fetchColumn());
        $logged = self::$db->query("SELECT person_id, what_id FROM rpos_activity WHERE action = 'nte.made' ORDER BY activity_id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        $this->assertSame(['person_id' => 1, 'what_id' => '3'], ['person_id' => (int) $logged['person_id'], 'what_id' => (string) $logged['what_id']], "made by Radiance support, about kim");

        // with a hearing and a preventive suspension, in English, as a Word file
        [$status, $headers, $docx] = self::request($jar, 'POST', 'nte/make/3', ['lang' => 'en', 'hearing_at' => '2026-11-03T10:00', 'hearing_place' => 'the shop office',
            'suspend' => '1', 'suspend_start' => '2026-10-28', 'suspend_days' => '15', 'days' => '7', 'as' => 'word'] + $post);
        $this->assertSame(200, $status);
        $this->assertSame('application/vnd.openxmlformats-officedocument.wordprocessingml.document', $headers['content-type'] ?? '');
        $this->assertStringContainsString('attachment; filename="NTE Kim Cruz 2026-10-28.docx"', $headers['content-disposition'] ?? '');
        $file = tempnam(sys_get_temp_dir(), 'rpos-nte-test-');
        file_put_contents($file, $docx);
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($file) === true, 'a .docx is a zip');
        $xml = html_entity_decode((string) $zip->getFromName('word/document.xml'), ENT_QUOTES | ENT_XML1);
        $zip->close();
        unlink($file);
        $this->assertStringContainsString('NOTICE TO EXPLAIN', $xml);
        $this->assertStringContainsString('within seven (7) days from your receipt of this notice', $xml);
        $this->assertStringContainsString('A hearing or conference is set on November 3, 2026, 10:00 AM at the shop office.', $xml);
        $this->assertStringContainsString('preventive suspension from October 28, 2026 to November 11, 2026 (15 days)', $xml);
        $this->assertStringContainsString('serious and imminent threat', $xml);
        $this->assertStringContainsString('in sale POS', $xml);

        // a shared account's notice names the person who used it
        [, , $html] = self::request($jar, 'POST', 'nte/make/3', ['to_name' => 'Jerry Santos'] + $post);
        $this->assertStringContainsString('Jerry Santos, Kahera', html_entity_decode($html, ENT_QUOTES));

        // what due process asks for is asked for
        foreach ([['days' => '3'], ['days' => '31'], ['suspend' => '1', 'suspend_days' => '40'], ['ground' => ''], ['signer' => ''], ['facts' => [], 'extra' => ''], ['hearing_at' => '2026-11-03T10:00', 'hearing_place' => '']] as $bad) {
            [$status] = self::request($jar, 'POST', 'nte/make/3', $bad + $post);
            $this->assertSame(422, $status, json_encode($bad));
        }
    }

    public function test_who_may_make_an_nte(): void
    {
        // the shop's admin (the Employees permission): yes, and the Employees list has it on each row
        $manager = self::sign_in('manager', 'manager-password');
        $this->assertSame(200, self::request($manager, 'GET', 'nte/person/3')[0]);
        [, , $list] = self::request($manager, 'GET', 'employees/search?limit=25&offset=0', [], true);
        $this->assertStringContainsString('nte/person/3', $list);
        // a person without it: no
        $kim = self::sign_in('kim', 'x');
        $this->assertSame(404, self::request($kim, 'GET', 'nte/person/4')[0]);
        // super, or no one: never the person of one
        [$jar, $csrf] = self::support();
        $this->assertSame(404, self::request($jar, 'GET', 'nte/person/1')[0]);
        $this->assertSame(404, self::request($jar, 'GET', 'nte/person/999')[0]);
        $this->assertSame(404, self::request($jar, 'GET', 'nte/make/3')[0], 'a POST only');
        // the scorecard links each person's
        $this->assertStringContainsString('nte/person/3?range=all', self::section($jar, 'scorecard'));
        // not while viewing as an employee (#130)
        self::request($jar, 'POST', 'sso/view_as/2', ['csrf_token' => $csrf], true);
        $this->assertSame(404, self::request($jar, 'GET', 'nte/person/3')[0]);
        self::request($jar, 'POST', 'sso/stop_view', ['csrf_token' => $csrf], true);
    }
}

/** the checks' names, as the page lists them (modules/investigation/lib/Investigation_checks.php) */
final class Investigation_checks_list
{
    public const CHECKS = ['below_cost', 'split_receivings', 'dr_lines', 'voids', 'returns', 'scpwd_ids', 'price_changes', 'stock_adjustments', 'cash_shifts', 'off_hours', 'temporary_items', 'suspended', 'sensitive'];
}

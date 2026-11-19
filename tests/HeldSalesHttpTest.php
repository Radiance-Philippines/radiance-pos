<?php
use PHPUnit\Framework\TestCase;

/*
 * Held sales are each cashier's own (#218; owner, 2026-11-07: "bawal mag share ng cart ang mga cashier"; his dialogs:
 * "Sariling hold lang", "Hold lang; Quote/WO pang-lahat"), over HTTP end to end through Trongate, modules/guard and the
 * Sales controller, on a throwaway shop under dev/tenants (made as tools/new-shop.php makes one, removed afterwards)
 * served by `php -S` with dev/router.php:
 *   - On hold shows a cashier only the sales she put on hold herself (a sale, an invoice, a return), with every quote
 *     and work order of anyone; with a customer chosen, that customer's, by the same rule;
 *   - whoever holds the Employees module (the owner, an admin) sees every held sale with its cashier's name, a deleted
 *     cashier's too, and resumes any of them;
 *   - Resume of another cashier's held sale by its id is refused (403, said plainly in the person's language, logged),
 *     the sale and the cart on the register stay as they were; a quote or a work order is resumed by anyone;
 *   - the refusal has the same key in en-US and tl-PH, in the same place, in Tagalog.
 * And on every path that opens a sale by its number (#219; owner's dialog, 2026-11-07), for whoever does not hold
 * Employees, another cashier's held sale is refused (403, said plainly, logged with the path) and nothing changes:
 *   - Return by its number (POS n, or its invoice number) brings none of its lines;
 *   - its receipt, invoice and email preview pages, and Send by email;
 *   - Daily Sales' Update neither opens nor saves it (its cashier is never changed), for whoever sees the whole shop's
 *     sales too.
 * Her own hold, a quote or work order of anyone, a completed sale, and everything for an Employees holder: as before,
 * and so is "whose sales you may see" in Daily Sales (another's sale is not found there for whoever sees only her own).
 */
require_once __DIR__ . '/../tools/new-shop.php';

final class HeldSalesHttpTest extends TestCase
{
    /** rpos_sales_held_not_yours_open (#219), in en-US and tl-PH */
    private const OPEN_EN = 'This sale was put on hold by another cashier. Only that cashier, or the owner, can open it.';
    private const OPEN_TL = 'Naka-hold ang bentang ito ng ibang kahera. Siya lang, o ang may-ari, ang pwedeng magbukas nito.';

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
        self::$slug = 'rpos-held-test-' . bin2hex(random_bytes(3));
        self::$dir = dirname(__DIR__) . '/dev/tenants/' . self::$slug;
        mkdir(self::$dir, 0700, true);
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::$port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        file_put_contents(self::$dir . '/.env', 'BASE_URL=http://127.0.0.1:' . self::$port . '/' . self::$slug . "/\nENV=local\nDB_DRIVER=sqlite\n");
        rpos_new_shop_build(self::$dir . '/pos.sqlite', ['company' => 'Held Test', 'address' => 'Lipa', 'phone' => '', 'email' => '', 'location' => '',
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
        if (self::$dir !== '' && is_dir(self::$dir)) {
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::$dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($it as $f) {
                $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
            }
            rmdir(self::$dir);
        }
        foreach (glob(sys_get_temp_dir() . '/rpos-held-jar-*') ?: [] as $jar) {
            @unlink($jar);
        }
    }

    protected function setUp(): void
    {
        if (self::$server === null) {
            $this->markTestSkipped('needs proc_open and curl');
        }
    }

    /**
     * kim (3) and ivan (5, who reads Tagalog) sell at the branch; old (7) sold there once and is deleted; the manager
     * (2) holds Employees. Customer 20. The held sales, each with its comment to find it by and one line of its own item
     * ("Line of <comment>", so the register shows which sale it holds):
     *   11 kim's sale, 12 ivan's sale, 13 ivan's quote Q-1, 14 ivan's work order W-1, 15 ivan's invoice INV-15, 16
     *   ivan's return, 17 old's sale, 18 ivan's sale for customer 20, 19 kim's sale for customer 20
     * and two completed sales: 21 ivan's ("ivan done", invoice INV-21), 22 kim's ("kim done"). kim sees the whole shop's
     * sales in Daily Sales (reports_sales, reports_sales_all); ivan only his own (reports_sales).
     */
    private static function seed(PDO $db): void
    {
        $row = static function (string $table, array $values) use ($db): void {
            $db->prepare('INSERT INTO ' . $table . ' (' . implode(', ', array_keys($values)) . ') VALUES (' . implode(', ', array_fill(0, count($values), '?')) . ')')->execute(array_values($values));
        };
        $person = static fn (int $id, string $first, string $last): mixed => $row('people', ['person_id' => $id, 'first_name' => $first, 'last_name' => $last, 'phone_number' => '', 'email' => '',
            'address_1' => '', 'address_2' => '', 'city' => '', 'state' => '', 'zip' => '', 'country' => '', 'comments' => '']);
        foreach ([3 => ['Kim', 'Cruz', 'kim', 0, ''], 5 => ['Ivan', 'Santos', 'ivan', 0, 'tl-PH'], 7 => ['Old', 'Timer', 'old', 1, '']] as $id => [$first, $last, $user, $deleted, $code]) {
            $person($id, $first, $last);
            $row('employees', ['username' => $user, 'password' => password_hash($user . '-password', PASSWORD_BCRYPT, ['cost' => 4]), 'person_id' => $id, 'deleted' => $deleted, 'hash_version' => 2,
                'language' => '', 'language_code' => $code]);
            $row('grants', ['permission_id' => 'sales', 'person_id' => $id, 'menu_group' => 'home']);
            $row('grants', ['permission_id' => 'sales_stock', 'person_id' => $id, 'menu_group' => '--']);
        }
        foreach ([3 => ['reports_sales', 'reports_sales_all'], 5 => ['reports_sales']] as $id => $permissions) {
            foreach ($permissions as $permission) {
                $row('grants', ['permission_id' => $permission, 'person_id' => $id, 'menu_group' => '--']);
            }
        }
        $person(20, 'Juan', 'Dela Cruz');
        $row('customers', ['person_id' => 20, 'employee_id' => 2]);
        $sales = [
            11 => [3, 0, null, null, null, 'kim sale'], 12 => [5, 0, null, null, null, 'ivan sale'], 13 => [5, 3, null, 'Q-1', null, 'ivan quote'],
            14 => [5, 2, null, null, 'W-1', 'ivan work order'], 15 => [5, 1, null, null, null, 'ivan invoice'], 16 => [5, 4, null, null, null, 'ivan return'],
            17 => [7, 0, null, null, null, 'old sale'], 18 => [5, 0, 20, null, null, 'ivan for juan'], 19 => [3, 0, 20, null, null, 'kim for juan'],
            21 => [5, 0, null, null, null, 'ivan done'], 22 => [3, 0, null, null, null, 'kim done'],
        ];
        $invoices = [15 => 'INV-15', 21 => 'INV-21'];
        foreach ($sales as $sale => [$by, $type, $customer, $quote, $work_order, $comment]) {
            $row('items', ['item_id' => $sale, 'name' => 'Line of ' . $comment, 'category' => 'Medical', 'description' => '', 'cost_price' => 500, 'unit_price' => 10000,
                'allow_alt_description' => 0, 'is_serialized' => 0, 'stock_type' => 0, 'item_type' => 0, 'deleted' => 0]);
            $row('item_quantities', ['item_id' => $sale, 'location_id' => 1, 'quantity' => 10000]);
            $row('sales', ['sale_id' => $sale, 'sale_time' => date('Y-m-d') . ' 09:' . $sale . ':00', 'customer_id' => $customer, 'employee_id' => $by, 'comment' => $comment,
                'invoice_number' => $invoices[$sale] ?? null, 'quote_number' => $quote, 'work_order_number' => $work_order, 'sale_status' => $sale > 20 ? 0 : 1, 'sale_type' => $type]);
            $row('sales_items', ['sale_id' => $sale, 'item_id' => $sale, 'line' => 1, 'description' => '', 'serialnumber' => '', 'quantity_purchased' => $type === 4 ? -1000 : 1000,
                'item_cost_price' => 500, 'item_unit_price' => 10000, 'discount' => 0, 'discount_type' => 0, 'item_location' => 1, 'print_option' => 0]);
        }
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
    private static function sign_in(string $username, string $password): array
    {
        $jar = sys_get_temp_dir() . '/rpos-held-jar-' . bin2hex(random_bytes(4));
        [, , $page] = self::request($jar, 'GET', 'login');
        preg_match('/name="csrf_token" value="([0-9a-f]+)"/', $page, $m);
        [$status] = self::request($jar, 'POST', 'login/submit', ['username' => $username, 'password' => $password, 'csrf_token' => $m[1] ?? '']);
        TestCase::assertSame(302, $status);
        [$status, , $register] = self::request($jar, 'GET', 'sales');
        TestCase::assertSame(200, $status, 'the register opens for ' . $username);
        preg_match('/<meta name="csrf-token" content="([0-9a-f]+)"/', $register, $t);
        TestCase::assertNotEmpty($t[1] ?? '', 'signed in as ' . $username);

        return [$jar, $t[1]];
    }

    /** The comments of the held sales the On hold dialog lists, in its order */
    private static function on_hold(string $jar): array
    {
        [$status, , $html] = self::request($jar, 'GET', 'sales/suspended', [], true);
        TestCase::assertSame(200, $status);
        preg_match_all('#hx-vals=\'\{&quot;suspended_sale_id&quot;:&quot;(\d+)&quot;\}\'#', $html, $m);

        return array_map(static fn (string $id): string => (string) self::$db->query('SELECT comment FROM sales WHERE sale_id = ' . (int) $id)->fetchColumn(), $m[1]);
    }

    private static function sale(int $id): array
    {
        return self::$db->query('SELECT * FROM sales WHERE sale_id = ' . $id)->fetch(PDO::FETCH_ASSOC);
    }

    /** The held sales (by comment) whose line the register shows: the sale on it */
    private static function lines(string $html): array
    {
        $comments = self::$db->query('SELECT comment FROM sales WHERE sale_status = 1 ORDER BY sale_id')->fetchAll(PDO::FETCH_COLUMN);

        return array_values(array_filter($comments, static fn (string $c): bool => str_contains($html, 'Line of ' . $c)));
    }

    /** The held sale on the register (lines()), the page drawn again */
    private static function on_register(string $jar): array
    {
        [, , $html] = self::request($jar, 'GET', 'sales');

        return self::lines($html);
    }

    /** The summaries of the refusals logged for a person since $after (an activity_id) */
    private static function refusals(int $person, int $after): array
    {
        return self::$db->query("SELECT summary FROM rpos_activity WHERE action = 'sale.refused' AND person_id = $person AND activity_id > $after ORDER BY activity_id")->fetchAll(PDO::FETCH_COLUMN);
    }

    private static function last_activity(): int
    {
        return (int) self::$db->query('SELECT COALESCE(MAX(activity_id), 0) FROM rpos_activity')->fetchColumn();
    }

    /** Asserts a 403 answered as a toast (#219): the toast for HTMX, the same words as plain text by hand */
    private static function assert_toast_refusal(array $answer, bool $htmx, string $words, string $what): void
    {
        [$status, $headers, $body] = $answer;
        TestCase::assertSame(403, $status, $what);
        if ($htmx) {
            TestCase::assertStringContainsString($words, $headers['hx-trigger'] ?? '', $what);
            TestCase::assertSame('none', $headers['hx-reswap'] ?? '', $what);
        } else {
            TestCase::assertStringStartsWith('text/plain', $headers['content-type'] ?? '', $what);
            TestCase::assertSame($words, $body, $what);
        }
    }

    /** The Update dialog's fields of a held sale as they are, with $employee_id its cashier */
    private static function update_fields(int $sale_id, int $employee_id, string $token): array
    {
        $sale = self::sale($sale_id);

        return ['rpos_action' => 'submit', 'date' => date('m/d/Y h:i:s A', (int) strtotime($sale['sale_time'])), 'customer_id' => (string) ($sale['customer_id'] ?? ''),
            'employee_id' => (string) $employee_id, 'comment' => $sale['comment'], 'number_of_payments' => '0', 'csrf_token' => $token];
    }

    public function test_a_cashier_sees_only_her_own_holds_and_every_quote_and_work_order(): void
    {
        [$kim] = self::sign_in('kim', 'kim-password');
        $this->assertSame(['kim sale', 'ivan quote', 'ivan work order', 'kim for juan'], self::on_hold($kim));
        [$ivan] = self::sign_in('ivan', 'ivan-password');
        $this->assertSame(['ivan sale', 'ivan quote', 'ivan work order', 'ivan invoice', 'ivan return', 'ivan for juan'], self::on_hold($ivan));
    }

    public function test_whoever_holds_employees_sees_every_hold_with_its_cashiers_name(): void
    {
        [$manager, $token] = self::sign_in('manager', 'manager-password');
        $this->assertSame(['kim sale', 'ivan sale', 'ivan quote', 'ivan work order', 'ivan invoice', 'ivan return', 'old sale', 'ivan for juan', 'kim for juan'], self::on_hold($manager));
        [, , $html] = self::request($manager, 'GET', 'sales/suspended', [], true);
        foreach (['Kim Cruz', 'Ivan Santos', 'Old Timer'] as $name) {
            $this->assertStringContainsString('<td>' . $name . '</td>', $html, 'the cashier of each hold is named');
        }
        // and resumes any of them: another cashier's, a deleted cashier's (a hold left behind is cleared this way)
        foreach ([12 => 'ivan sale', 17 => 'old sale', 11 => 'kim sale'] as $sale => $comment) {
            [$status, , $body] = self::request($manager, 'POST', 'sales/unsuspend', ['suspended_sale_id' => (string) $sale, 'csrf_token' => $token], true);
            $this->assertSame(200, $status, 'POS ' . $sale);
            $this->assertSame([$comment], self::lines($body));
        }
    }

    public function test_resuming_another_cashiers_hold_by_its_id_is_refused_and_changes_nothing(): void
    {
        [$kim, $token] = self::sign_in('kim', 'kim-password');
        // her own: resumed
        [$status, , $body] = self::request($kim, 'POST', 'sales/unsuspend', ['suspended_sale_id' => '11', 'csrf_token' => $token], true);
        $this->assertSame(200, $status);
        $this->assertSame(['kim sale'], self::lines($body));
        $before = array_map(static fn (int $id): array => self::sale($id), [12, 15, 16, 17, 18]);
        $logged = (int) self::$db->query("SELECT COUNT(*) FROM rpos_activity WHERE action = 'sale.refused' AND person_id = 3")->fetchColumn();
        // ivan's sale, invoice, return and customer sale, and a deleted cashier's sale: by a hand-made POST, refused
        foreach ([12, 15, 16, 17, 18] as $sale) {
            foreach ([true, false] as $htmx) {
                [$status, , $body] = self::request($kim, 'POST', 'sales/unsuspend', ['suspended_sale_id' => (string) $sale, 'csrf_token' => $token], $htmx);
                $this->assertSame(403, $status, 'POS ' . $sale);
                $this->assertStringContainsString('This sale was put on hold by another cashier. Only that cashier, or the owner, can resume it.', $body, 'POS ' . $sale);
                $this->assertSame([], self::lines($body), 'none of its lines shown');
            }
        }
        // nothing changed: the sales, and the sale on her register is still her own
        $this->assertSame($before, array_map(static fn (int $id): array => self::sale($id), [12, 15, 16, 17, 18]));
        $this->assertSame(['kim sale'], self::on_register($kim));
        $refused = self::$db->query("SELECT what_id, summary FROM rpos_activity WHERE action = 'sale.refused' AND person_id = 3 ORDER BY activity_id")->fetchAll(PDO::FETCH_ASSOC);
        $this->assertCount($logged + 10, $refused, 'each refusal logged');
        $this->assertSame(['what_id' => '12', 'summary' => 'POS 12 · held by another cashier'], $refused[$logged]);

        // in the person's own language: ivan reads Tagalog
        [$ivan, $token] = self::sign_in('ivan', 'ivan-password');
        [$status, , $body] = self::request($ivan, 'POST', 'sales/unsuspend', ['suspended_sale_id' => '19', 'csrf_token' => $token], true);
        $this->assertSame(403, $status);
        $this->assertStringContainsString('Naka-hold ang bentang ito ng ibang kahera. Siya lang, o ang may-ari, ang pwedeng magtuloy nito.', $body);
        $this->assertSame([], self::on_register($ivan));
    }

    public function test_quotes_and_work_orders_are_resumed_by_anyone(): void
    {
        [$kim, $token] = self::sign_in('kim', 'kim-password');
        foreach ([13 => 'ivan quote', 14 => 'ivan work order'] as $sale => $comment) {
            [$status, , $body] = self::request($kim, 'POST', 'sales/unsuspend', ['suspended_sale_id' => (string) $sale, 'csrf_token' => $token], true);
            $this->assertSame(200, $status, 'POS ' . $sale);
            $this->assertSame([$comment], self::lines($body));
        }
        $this->assertSame(['ivan work order'], self::on_register($kim));
    }

    public function test_with_a_customer_chosen_the_list_keeps_the_rule(): void
    {
        [$kim, $token] = self::sign_in('kim', 'kim-password');
        [$status] = self::request($kim, 'POST', 'sales/select_customer', ['customer' => '20', 'csrf_token' => $token], true);
        $this->assertSame(200, $status);
        $this->assertSame(['kim for juan'], self::on_hold($kim), "Juan's held sales: hers, never ivan's");
        [$manager, $token] = self::sign_in('manager', 'manager-password');
        self::request($manager, 'POST', 'sales/select_customer', ['customer' => '20', 'csrf_token' => $token], true);
        $this->assertSame(['ivan for juan', 'kim for juan'], self::on_hold($manager));
    }

    public function test_return_by_the_number_of_another_cashiers_hold_is_refused_and_brings_none_of_its_lines(): void
    {
        [$kim, $token] = self::sign_in('kim', 'kim-password');
        [$status] = self::request($kim, 'POST', 'sales/change_mode', ['mode' => 'return', 'csrf_token' => $token], true);
        $this->assertSame(200, $status);
        // her own: its lines come back, negated, into the return
        [$status, , $body] = self::request($kim, 'POST', 'sales/add', ['item' => 'POS 11', 'csrf_token' => $token], true);
        $this->assertSame(200, $status);
        $this->assertSame(['kim sale'], self::lines($body));
        $before = array_map(static fn (int $id): array => self::sale($id), [12, 15, 16, 17, 18]);
        $after = self::last_activity();
        // ivan's sale, invoice, return and customer sale, and a deleted cashier's sale: refused
        foreach ([12, 15, 16, 17, 18] as $sale) {
            foreach ([true, false] as $htmx) {
                [$status, , $body] = self::request($kim, 'POST', 'sales/add', ['item' => 'POS ' . $sale, 'csrf_token' => $token], $htmx);
                $this->assertSame(403, $status, 'POS ' . $sale);
                $this->assertStringContainsString(self::OPEN_EN, $body, 'POS ' . $sale);
                $this->assertSame([], self::lines($body), 'none of its lines shown');
            }
        }
        $this->assertSame($before, array_map(static fn (int $id): array => self::sale($id), [12, 15, 16, 17, 18]));
        $this->assertSame(['kim sale'], self::on_register($kim), 'the return on her register is still her own sale');
        $refused = self::refusals(3, $after);
        $this->assertCount(10, $refused, 'each refusal logged');
        $this->assertSame('POS 12 · held by another cashier · return', $refused[0]);

        // a quote, a work order and a completed sale of another cashier: returned as before
        foreach ([13 => 'ivan quote', 14 => 'ivan work order'] as $sale => $comment) {
            [$status, , $body] = self::request($kim, 'POST', 'sales/add', ['item' => 'POS ' . $sale, 'csrf_token' => $token], true);
            $this->assertSame(200, $status, 'POS ' . $sale);
            $this->assertSame([$comment], self::lines($body));
        }
        [$status, , $body] = self::request($kim, 'POST', 'sales/add', ['item' => 'POS 21', 'csrf_token' => $token], true);
        $this->assertSame(200, $status);
        $this->assertStringContainsString('Line of ivan done', $body);

        // by its invoice number too (invoices on), as the register reads a receipt number
        self::$db->exec("UPDATE app_config SET value = '1' WHERE key = 'invoice_enable'");
        try {
            [$status, , $body] = self::request($kim, 'POST', 'sales/add', ['item' => 'INV-15', 'csrf_token' => $token], true);
            $this->assertSame(403, $status);
            $this->assertStringContainsString(self::OPEN_EN, $body);
            [$status, , $body] = self::request($kim, 'POST', 'sales/add', ['item' => 'INV-21', 'csrf_token' => $token], true);
            $this->assertSame(200, $status);
            $this->assertStringContainsString('Line of ivan done', $body);
        } finally {
            self::$db->exec("UPDATE app_config SET value = '0' WHERE key = 'invoice_enable'");
        }
        $this->assertSame('POS 15 · held by another cashier · return', self::refusals(3, $after)[10]);

        // whoever holds Employees returns any of them
        [$manager, $token] = self::sign_in('manager', 'manager-password');
        self::request($manager, 'POST', 'sales/change_mode', ['mode' => 'return', 'csrf_token' => $token], true);
        [$status, , $body] = self::request($manager, 'POST', 'sales/add', ['item' => 'POS 12', 'csrf_token' => $token], true);
        $this->assertSame(200, $status);
        $this->assertSame(['ivan sale'], self::lines($body));

        // in the person's own language: ivan reads Tagalog
        [$ivan, $token] = self::sign_in('ivan', 'ivan-password');
        self::request($ivan, 'POST', 'sales/change_mode', ['mode' => 'return', 'csrf_token' => $token], true);
        [$status, , $body] = self::request($ivan, 'POST', 'sales/add', ['item' => 'POS 11', 'csrf_token' => $token], true);
        $this->assertSame(403, $status);
        $this->assertStringContainsString(self::OPEN_TL, $body);
        $this->assertSame([], self::on_register($ivan));
    }

    public function test_the_receipt_invoice_and_email_of_another_cashiers_hold_are_refused(): void
    {
        [$kim, $token] = self::sign_in('kim', 'kim-password');
        $after = self::last_activity();
        foreach ([12, 15, 16, 17, 18] as $sale) {
            foreach (['sales/receipt/' . $sale, 'sales/invoice/' . $sale, 'sales/email_preview/' . $sale . '/receipt'] as $page) {
                [$status, , $body] = self::request($kim, 'GET', $page);
                $this->assertSame(403, $status, $page);
                $this->assertStringContainsString(self::OPEN_EN, $body, $page);
                $this->assertStringNotContainsString('Line of', $body, $page);
            }
            foreach (['sales/send_receipt/' . $sale, 'sales/send_pdf/' . $sale . '/invoice'] as $path) {
                foreach ([true, false] as $htmx) {
                    self::assert_toast_refusal(self::request($kim, 'POST', $path, ['csrf_token' => $token], $htmx), $htmx, self::OPEN_EN, $path);
                }
            }
        }
        $refused = self::refusals(3, $after);
        $this->assertCount(35, $refused, 'each refusal logged');
        $this->assertSame(['POS 12 · held by another cashier · receipt', 'POS 12 · held by another cashier · invoice', 'POS 12 · held by another cashier · email',
            'POS 12 · held by another cashier · email'], array_slice($refused, 0, 4));

        // her own, a quote, a work order, and a completed sale of another cashier: as before
        foreach ([11 => 'kim sale', 13 => 'ivan quote', 14 => 'ivan work order', 21 => 'ivan done'] as $sale => $comment) {
            foreach (['sales/receipt/' . $sale, 'sales/invoice/' . $sale, 'sales/email_preview/' . $sale . '/receipt'] as $page) {
                [$status, , $body] = self::request($kim, 'GET', $page);
                $this->assertSame(200, $status, $page);
                $this->assertStringContainsString('Line of ' . $comment, $body, $page);
                $this->assertStringNotContainsString(self::OPEN_EN, $body, $page);
            }
            // no email on the sale: Send says so, as before
            [$status, $headers] = self::request($kim, 'POST', 'sales/send_receipt/' . $sale, ['csrf_token' => $token], true);
            $this->assertSame(200, $status, 'POS ' . $sale);
            $this->assertStringContainsString('This customer has no email address that works.', $headers['hx-trigger'] ?? '');
        }
        $this->assertCount(35, self::refusals(3, $after), 'nothing more refused');

        // whoever holds Employees opens every one
        [$manager, $token] = self::sign_in('manager', 'manager-password');
        foreach ([12 => 'ivan sale', 17 => 'old sale'] as $sale => $comment) {
            foreach (['sales/receipt/' . $sale, 'sales/invoice/' . $sale, 'sales/email_preview/' . $sale . '/receipt'] as $page) {
                [$status, , $body] = self::request($manager, 'GET', $page);
                $this->assertSame(200, $status, $page);
                $this->assertStringContainsString('Line of ' . $comment, $body, $page);
            }
            [$status] = self::request($manager, 'POST', 'sales/send_receipt/' . $sale, ['csrf_token' => $token], true);
            $this->assertSame(200, $status);
        }

        // in the person's own language: ivan reads Tagalog
        [$ivan] = self::sign_in('ivan', 'ivan-password');
        [$status, , $body] = self::request($ivan, 'GET', 'sales/receipt/11');
        $this->assertSame(403, $status);
        $this->assertStringContainsString(self::OPEN_TL, $body);
        [$status, , $body] = self::request($ivan, 'GET', 'sales/receipt/22');
        $this->assertSame(404, $status, "kim's completed sale: not his to open (#425)");
        $this->assertStringNotContainsString('Line of kim done', $body);
    }

    /** the words and status the Sales list answers a sale the person may not open: Daily Sales' 404 "no sale with that number" */
    private const NOT_FOUND_EN = 'There is no sale with that number.';
    private const NOT_FOUND_TL = 'Walang benta na may ganyang numero.';

    public function test_a_cashier_opens_only_her_own_past_sales_by_every_route(): void
    {
        // ivan (reports_sales only) and a sale of kim's, completed (22), by every route that shows a sale by its id (#425)
        [$ivan, $token] = self::sign_in('ivan', 'ivan-password');
        $after = self::last_activity();
        foreach (['sales/receipt/22', 'sales/invoice/22', 'sales/email_preview/22/receipt', 'sales/email_preview/22/invoice'] as $page) {
            [$status, , $body] = self::request($ivan, 'GET', $page);
            $this->assertSame(404, $status, $page);
            $this->assertStringContainsString(self::NOT_FOUND_TL, $body, $page . ' in his language');
            $this->assertStringNotContainsString('Line of kim done', $body, $page);
        }
        foreach (['sales/send_receipt/22', 'sales/send_pdf/22/invoice'] as $path) {
            [, $headers] = self::request($ivan, 'POST', $path, ['csrf_token' => $token], true);
            $this->assertStringContainsString(self::NOT_FOUND_TL, $headers['hx-trigger'] ?? '', $path);
            $this->assertSame('none', $headers['hx-reswap'] ?? '', $path);
        }
        // the same answer the list gives
        [$status, , $body] = self::request($ivan, 'GET', 'sales/edit/22', [], true);
        $this->assertSame(404, $status);
        $this->assertStringContainsString(self::NOT_FOUND_TL, $body);
        $this->assertSame([], self::refusals(5, $after), 'a not-found, as the list gives, is not a held-sale refusal');

        // his own completed sale (21): receipt, reprint pages and the email preview open as before
        foreach (['sales/receipt/21', 'sales/invoice/21', 'sales/email_preview/21/receipt'] as $page) {
            [$status, , $body] = self::request($ivan, 'GET', $page);
            $this->assertSame(200, $status, $page);
            $this->assertStringContainsString('Line of ivan done', $body, $page);
        }
        [$status, $headers] = self::request($ivan, 'POST', 'sales/send_receipt/21', ['csrf_token' => $token], true);
        $this->assertSame(200, $status);
        $this->assertStringNotContainsString(self::NOT_FOUND_TL, $headers['hx-trigger'] ?? '');

        // and his own hold opens, another cashier's hold is still the held refusal (#219)
        [$status, , $body] = self::request($ivan, 'GET', 'sales/receipt/12');
        $this->assertSame(200, $status);
        $this->assertStringContainsString('Line of ivan sale', $body);
        [$status, , $body] = self::request($ivan, 'GET', 'sales/receipt/11');
        $this->assertSame(403, $status);
        $this->assertStringContainsString(self::OPEN_TL, $body);
    }

    public function test_whoever_sees_all_sales_opens_anyones_receipt_and_an_own_only_cashier_is_refused_in_english(): void
    {
        // kim holds reports_sales_all; the manager everything
        foreach ([['kim', 'kim-password'], ['manager', 'manager-password']] as [$user, $password]) {
            [$jar, $token] = self::sign_in($user, $password);
            foreach (['sales/receipt/21', 'sales/invoice/21', 'sales/email_preview/21/receipt'] as $page) {
                [$status, , $body] = self::request($jar, 'GET', $page);
                $this->assertSame(200, $status, $user . ' ' . $page);
                $this->assertStringContainsString('Line of ivan done', $body, $user . ' ' . $page);
            }
            [$status, $headers] = self::request($jar, 'POST', 'sales/send_receipt/21', ['csrf_token' => $token], true);
            $this->assertSame(200, $status, $user);
            $this->assertStringNotContainsString(self::NOT_FOUND_EN, $headers['hx-trigger'] ?? '', $user);
        }
        // a cashier with own-sales access who reads English: kim's sale is not found
        self::$db->exec("INSERT INTO people (person_id, first_name, last_name, phone_number, email, address_1, address_2, city, state, zip, country, comments) VALUES (30, 'Own', 'Only', '', '', '', '', '', '', '', '', '')");
        self::$db->exec("INSERT INTO employees (username, password, person_id, deleted, hash_version, language, language_code) VALUES ('own', '" . password_hash('own-password', PASSWORD_BCRYPT, ['cost' => 4]) . "', 30, 0, 2, '', '')");
        self::$db->exec("INSERT INTO grants (permission_id, person_id, menu_group) VALUES ('sales', 30, 'home'), ('sales_stock', 30, '--'), ('reports_sales', 30, '--')");
        [$own] = self::sign_in('own', 'own-password');
        [$status, , $body] = self::request($own, 'GET', 'sales/receipt/22');
        $this->assertSame(404, $status);
        $this->assertStringContainsString(self::NOT_FOUND_EN, $body);
    }

    public function test_daily_sales_update_neither_opens_nor_saves_another_cashiers_hold(): void
    {
        // kim sees the whole shop's sales: still never another cashier's held sale
        [$kim, $token] = self::sign_in('kim', 'kim-password');
        $before = array_map(static fn (int $id): array => self::sale($id), [12, 15, 16, 17, 18]);
        $after = self::last_activity();
        foreach ([12, 15, 16, 17, 18] as $sale) {
            foreach ([true, false] as $htmx) {
                $answer = self::request($kim, 'GET', 'sales/edit/' . $sale, [], $htmx);
                self::assert_toast_refusal($answer, $htmx, self::OPEN_EN, 'sales/edit/' . $sale);
                $this->assertStringNotContainsString('name="employee_id"', $answer[2]);
                // handed over to her by a hand-made Submit: refused, its cashier unchanged
                self::assert_toast_refusal(self::request($kim, 'POST', 'sales/save/' . $sale, self::update_fields($sale, 3, $token), $htmx), $htmx, self::OPEN_EN, 'sales/save/' . $sale);
            }
        }
        $this->assertSame($before, array_map(static fn (int $id): array => self::sale($id), [12, 15, 16, 17, 18]));
        $refused = self::refusals(3, $after);
        $this->assertCount(20, $refused, 'each refusal logged');
        $this->assertSame(array_fill(0, 4, 'POS 12 · held by another cashier · update'), array_slice($refused, 0, 4));

        // her own, a quote, a work order: opened and saved as before; a completed sale of another cashier read-only
        foreach ([11 => 3, 13 => 5, 14 => 5] as $sale => $by) {
            [$status, , $dialog] = self::request($kim, 'GET', 'sales/edit/' . $sale, [], true);
            $this->assertSame(200, $status, 'POS ' . $sale);
            $this->assertStringContainsString('name="employee_id"', $dialog);
            [$status, $headers] = self::request($kim, 'POST', 'sales/save/' . $sale, self::update_fields($sale, $by, $token), true);
            $this->assertSame(200, $status, 'POS ' . $sale);
            $this->assertStringContainsString('Sale saved.', $headers['hx-trigger'] ?? '', 'POS ' . $sale);
            $this->assertSame($by, (int) self::sale($sale)['employee_id']);
        }
        [$status, , $dialog] = self::request($kim, 'GET', 'sales/edit/21', [], true);
        $this->assertSame(200, $status);
        $this->assertStringContainsString('data-rpos-sale-locked', $dialog);
        $this->assertCount(20, self::refusals(3, $after), 'nothing more refused');

        // whoever holds Employees opens and saves another cashier's held sale
        [$manager, $token] = self::sign_in('manager', 'manager-password');
        [$status, , $dialog] = self::request($manager, 'GET', 'sales/edit/12', [], true);
        $this->assertSame(200, $status);
        $this->assertStringContainsString('name="employee_id"', $dialog);
        [$status, $headers] = self::request($manager, 'POST', 'sales/save/12', self::update_fields(12, 5, $token), true);
        $this->assertSame(200, $status);
        $this->assertStringContainsString('Sale saved.', $headers['hx-trigger'] ?? '');

        // whoever sees only their own sales, as before: another cashier's sale, held or completed, is not found; his own
        // hold opens; in his language
        [$ivan, $token] = self::sign_in('ivan', 'ivan-password');
        foreach ([11, 22] as $sale) {
            [$status] = self::request($ivan, 'GET', 'sales/edit/' . $sale, [], true);
            $this->assertSame(404, $status, 'POS ' . $sale);
        }
        [$status, , $dialog] = self::request($ivan, 'GET', 'sales/edit/12', [], true);
        $this->assertSame(200, $status);
        $this->assertStringContainsString('name="employee_id"', $dialog);
        $this->assertSame($before, array_map(static fn (int $id): array => self::sale($id), [12, 15, 16, 17, 18]));
    }

    public function test_the_refusal_has_the_same_key_in_the_same_place_in_both_languages(): void
    {
        $lines = static function (string $code): array {
            $lang = [];
            include dirname(__DIR__) . "/language/$code/rpos_sales_lang.php";

            return $lang;
        };
        $en = $lines('en-US');
        $tl = $lines('tl-PH');
        $this->assertSame(array_keys($en), array_keys($tl), 'same keys, same order');
        foreach (['rpos_sales_held_not_yours', 'rpos_sales_held_not_yours_open'] as $key) {
            $this->assertSame(array_search($key, array_keys($en), true), array_search($key, array_keys($tl), true), $key);
            $this->assertNotSame($en[$key], $tl[$key], 'in Tagalog');
            $this->assertStringNotContainsString('%', $en[$key] . $tl[$key]);
        }
        $this->assertSame([self::OPEN_EN, self::OPEN_TL], [$en['rpos_sales_held_not_yours_open'], $tl['rpos_sales_held_not_yours_open']]);
        // the help says it too, in both
        $help = static function (string $code): string {
            $lang = [];
            include dirname(__DIR__) . "/language/$code/rpos_help_lang.php";

            return $lang['rpos_help_hold_a'];
        };
        $this->assertCount(3, \Radiance\Help::paragraphs($help('en-US')));
        $this->assertCount(3, \Radiance\Help::paragraphs($help('tl-PH')));
    }
}

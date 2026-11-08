<?php
use PHPUnit\Framework\TestCase;

/*
 * What a cashier may do, through the web server (found by the read-only sweep #151, the owner's dialog 2026-10-28):
 *   - cash counts (#153, "Owner/admin only, locked after Z"): a cashier sees, prints and opens only their own counts,
 *     never changes or deletes a closed one; the owner or an admin corrects or deletes one, but never once its day's
 *     Z-Reading is closed, and never moves one into such a day;
 *   - the register (#154, "Refuse until set"): a person who may sell but has no branch to sell from is refused, in
 *     plain words with who to ask, the register page and every register action alike.
 */
require_once __DIR__ . '/../tools/new-shop.php';

final class CashierLimitsHttpTest extends TestCase
{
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
        date_default_timezone_set('Asia/Manila');
        self::$slug = 'rpos-limits-test-' . bin2hex(random_bytes(3));
        self::$dir = dirname(__DIR__) . '/dev/tenants/' . self::$slug;
        mkdir(self::$dir, 0700, true);
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::$port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        file_put_contents(self::$dir . '/.env', 'BASE_URL=http://127.0.0.1:' . self::$port . '/' . self::$slug . "/\nENV=local\nDB_DRIVER=sqlite\n");
        rpos_new_shop_build(self::$dir . '/pos.sqlite', ['company' => 'Limits Test', 'address' => 'Lipa', 'phone' => '', 'email' => '', 'location' => '',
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
    }

    protected function setUp(): void
    {
        if (self::$server === null) {
            $this->markTestSkipped('needs proc_open and curl');
        }
    }

    private static function day(int $ago, string $time): string
    {
        return date('Y-m-d', strtotime("-$ago days")) . ' ' . $time;
    }

    /**
     * kim (3) and ivan (5) count cash and sell at the branch; nora (7) may sell but has no branch. Cash counts: #1 kim's
     * closed 2 days ago, #2 ivan's closed 2 days ago, #3 kim's open today, #4 kim's closed 5 days ago, a day a BIR
     * machine's Z-Reading has closed.
     */
    private static function seed(PDO $db): void
    {
        $row = static function (string $table, array $values) use ($db): void {
            $db->prepare('INSERT INTO ' . $table . ' (' . implode(', ', array_keys($values)) . ') VALUES (' . implode(', ', array_fill(0, count($values), '?')) . ')')->execute(array_values($values));
        };
        foreach ([3 => ['Kim', 'Cruz', 'kim'], 5 => ['Ivan', 'Santos', 'ivan'], 7 => ['Nora', 'Reyes', 'nora']] as $id => [$first, $last, $user]) {
            $row('people', ['person_id' => $id, 'first_name' => $first, 'last_name' => $last, 'phone_number' => '', 'email' => '', 'address_1' => '', 'address_2' => '', 'city' => '', 'state' => '', 'zip' => '', 'country' => '', 'comments' => '']);
            $row('employees', ['username' => $user, 'password' => password_hash($user . '-password', PASSWORD_BCRYPT, ['cost' => 4]), 'person_id' => $id, 'deleted' => 0, 'hash_version' => 2, 'language' => '', 'language_code' => '']);
            $row('grants', ['permission_id' => 'sales', 'person_id' => $id, 'menu_group' => 'home']);
        }
        foreach ([3, 5] as $id) {
            $row('grants', ['permission_id' => 'cashups', 'person_id' => $id, 'menu_group' => 'home']);
            $row('grants', ['permission_id' => 'sales_stock', 'person_id' => $id, 'menu_group' => '--']);
        }
        $count = static function (int $id, int $who, string $open, ?string $close) use ($row): void {
            $row('cash_up', ['cashup_id' => $id, 'open_date' => $open, 'close_date' => $close ?? $open, 'open_amount_cash' => 100000, 'transfer_amount_cash' => 0, 'note' => 0,
                'closed_amount_cash' => $close === null ? 0 : 100000, 'closed_amount_card' => 0, 'closed_amount_check' => 0, 'closed_amount_total' => $close === null ? 0 : 100000,
                'description' => '', 'open_employee_id' => $who, 'close_employee_id' => $who, 'deleted' => 0, 'closed_amount_due' => 0]);
        };
        $count(1, 3, self::day(2, '08:00:00'), self::day(2, '12:00:00'));
        $count(2, 5, self::day(2, '13:00:00'), self::day(2, '20:00:00'));
        $count(3, 3, self::day(0, '00:00:01'), null);
        $count(4, 3, self::day(5, '08:00:00'), self::day(5, '20:00:00'));
        $now = date('Y-m-d H:i:s');
        $row('rpos_machines', ['machine_id' => 1, 'name' => 'Counter 1', 'location_id' => 1, 'created_at' => $now, 'updated_at' => $now]);
        $row('rpos_z_readings', ['machine_id' => 1, 'z_counter' => 1, 'from_time' => self::day(6, '00:00:00'), 'to_time' => self::day(5, '22:00:00'), 'end_invoice' => 0, 'end_return' => 0,
            'end_void' => 0, 'end_void_id' => 0, 'beg_total' => 0, 'beg_reset' => 0, 'end_total' => 0, 'end_reset' => 0, 'closed_by' => 1, 'closed_at' => self::day(5, '22:00:00'), 'figures' => '{}']);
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
        $jar = sys_get_temp_dir() . '/rpos-limits-jar-' . bin2hex(random_bytes(4));
        [, , $page] = self::request($jar, 'GET', 'login');
        preg_match('/name="csrf_token" value="([0-9a-f]+)"/', $page, $m);
        self::request($jar, 'POST', 'login/submit', ['username' => $username, 'password' => $password, 'csrf_token' => $m[1] ?? '']);
        [, , $home] = self::request($jar, 'GET', 'home');
        preg_match('/<meta name="csrf-token" content="([0-9a-f]+)"/', $home, $t);

        return [$jar, $t[1] ?? ''];
    }

    /** The toast a refused HTMX request triggers */
    private static function toast(array $headers): string
    {
        return (string) (json_decode((string) ($headers['hx-trigger'] ?? '{}'), true)['rpos-toast']['message'] ?? '');
    }

    private static function list_html(string $jar): string
    {
        [, , $html] = self::request($jar, 'GET', 'cashups/search?start_date=' . date('Y-m-d', strtotime('-10 days')) . '&end_date=' . date('Y-m-d'), [], true);

        return $html;
    }

    private static function deleted(int $id): int
    {
        return (int) self::$db->query('SELECT deleted FROM cash_up WHERE cashup_id = ' . $id)->fetchColumn();
    }

    public function testACashierSeesAndOpensOnlyTheirOwnCountsAndNeverChangesAClosedOne(): void
    {
        [$kim, $token] = self::sign_in('kim', 'kim-password');
        $list = self::list_html($kim);
        $this->assertStringContainsString('cashups/slip/1', $list);
        $this->assertStringContainsString('cashups/slip/3', $list);
        $this->assertStringNotContainsString('cashups/slip/2', $list, "ivan's count is not kim's");
        // the closed ones have a lock in place of the edit link, the open one its closing
        $this->assertStringNotContainsString('cashups/view/1', $list);
        $this->assertStringContainsString('cashups/view/3', $list);
        $this->assertStringContainsString('only the owner or an admin can correct it', $list);
        // the open one has no closing yet (#176): a dash, not its opening's time and person as "closed"
        preg_match('#<tr\b(?:(?!</tr>).)*cashups/view/3(?:(?!</tr>).)*</tr>#s', $list, $row);
        $this->assertSame(3, substr_count($row[0] ?? '', '&mdash;'), 'closed date, closed by, closing cash');

        [$status, $headers] = self::request($kim, 'GET', 'cashups/view/1', [], true);
        $this->assertSame(403, $status);
        $this->assertStringContainsString('Only the owner or an admin can correct it', self::toast($headers));
        [$status, $headers] = self::request($kim, 'GET', 'cashups/view/2', [], true);
        $this->assertSame(403, $status);
        $this->assertStringContainsString("someone else's", self::toast($headers));
        [$status] = self::request($kim, 'GET', 'cashups/view/3', [], true);
        $this->assertSame(200, $status, 'her own open count: its closing');
        [$status] = self::request($kim, 'GET', 'cashups/view', [], true);
        $this->assertSame(403, $status, 'a new count only by its shift button');

        [$status] = self::request($kim, 'GET', 'cashups/slip/1');
        $this->assertSame(200, $status);
        [$status] = self::request($kim, 'GET', 'cashups/slip/2');
        $this->assertSame(404, $status, "ivan's slip is not hers");

        [$status] = self::request($kim, 'POST', 'cashups/save/1', ['csrf_token' => $token, 'description' => 'changed'], true);
        $this->assertSame(403, $status);
        $this->assertSame('', (string) self::$db->query('SELECT description FROM cash_up WHERE cashup_id = 1')->fetchColumn());
        [$status, $headers] = self::request($kim, 'POST', 'cashups/delete', ['csrf_token' => $token, 'ids' => [1]], true);
        $this->assertSame(403, $status);
        $this->assertStringContainsString('Only the owner or an admin can delete', self::toast($headers));
        $this->assertSame(0, self::deleted(1));
    }

    public function testTheOwnerCorrectsAClosedCountButNeverOnceItsDayIsClosedByAZReading(): void
    {
        [$owner, $token] = self::sign_in('manager', 'manager-password');
        $list = self::list_html($owner);
        foreach ([1, 2, 3, 4] as $id) {
            $this->assertStringContainsString('cashups/slip/' . $id, $list, 'the whole shop');
        }
        $this->assertStringContainsString('cashups/view/1', $list);
        $this->assertStringContainsString('cashups/view/2', $list);
        $this->assertStringNotContainsString('cashups/view/4', $list);
        $this->assertStringContainsString(htmlspecialchars("Locked: its day's Z-Reading is closed", ENT_QUOTES), $list);

        [$status, $headers] = self::request($owner, 'GET', 'cashups/view/4', [], true);
        $this->assertSame(403, $status);
        $this->assertStringContainsString('closed by its Z-Reading', self::toast($headers));
        [$status, $headers] = self::request($owner, 'POST', 'cashups/delete', ['csrf_token' => $token, 'ids' => [4]], true);
        $this->assertSame(403, $status);
        $this->assertStringContainsString('#4', self::toast($headers));
        $this->assertSame(0, self::deleted(4));

        // #1 opens to be corrected; moved into the Z-closed day it is refused, kept as it was
        [$status, , $form] = self::request($owner, 'GET', 'cashups/view/1', [], true);
        $this->assertSame(200, $status);
        $post = ['csrf_token' => $token];
        preg_match_all('/<input[^>]*\bname="([a-z_]+)"[^>]*\bvalue="([^"]*)"/', $form, $m, PREG_SET_ORDER);
        foreach ($m as [, $name, $value]) {
            $post[$name] = html_entity_decode($value, ENT_QUOTES);
        }
        foreach (['open_employee_id', 'close_employee_id'] as $who) {
            $post[$who] = '3';
        }
        unset($post['deleted'], $post['note']);
        $this->assertArrayHasKey('close_date', $post);
        $moved = $post;
        $moved['close_date'] = preg_replace('#^\d{2}/\d{2}/\d{4}#', date('m/d/Y', strtotime('-5 days')), $post['close_date']);
        $moved['open_date'] = preg_replace('#^\d{2}/\d{2}/\d{4}#', date('m/d/Y', strtotime('-5 days')), $post['open_date']);
        [$status, , $html] = self::request($owner, 'POST', 'cashups/save/1', $moved, true);
        $this->assertStringContainsString('in a day its Z-Reading has closed', $html);
        $this->assertSame(self::day(2, '12:00:00'), (string) self::$db->query('SELECT close_date FROM cash_up WHERE cashup_id = 1')->fetchColumn());

        // ivan's #2, closed two days ago, no Z: the owner deletes it (kept, marked)
        [$status] = self::request($owner, 'POST', 'cashups/delete', ['csrf_token' => $token, 'ids' => [2]], true);
        $this->assertSame(200, $status);
        $this->assertSame(1, self::deleted(2));
    }

    /** #158: the owner's setup checklist on Home: what is still to set up, each with its button; nothing for a cashier */
    public function testTheOwnersSetupListOnHomeSaysWhatIsLeftAndEachLineGoesWhenDone(): void
    {
        [$kim] = self::sign_in('kim', 'kim-password');
        [$status, , $html] = self::request($kim, 'GET', 'home/checklist', [], true);
        $this->assertSame(200, $status);
        $this->assertSame('', trim($html), 'a cashier gets nothing');

        [$owner, $token] = self::sign_in('manager', 'manager-password');
        [, , $home] = self::request($owner, 'GET', 'home');
        $this->assertStringContainsString('hx-get="http://127.0.0.1:' . self::$port . '/' . self::$slug . '/home/checklist"', $home, 'asked for after the page shows');
        [, , $html] = self::request($owner, 'GET', 'home/checklist', [], true);
        $this->assertStringContainsString("Sinag's setup list", htmlspecialchars_decode($html, ENT_QUOTES));
        $this->assertMatchesRegularExpression('/>(\d+ things|1 thing) left</', $html, 'the closed card says how many (#179)');
        $this->assertStringContainsString(htmlspecialchars("This PC isn't one of the shop's BIR machines", ENT_QUOTES), $html, 'the shop has a machine, this browser is not it');
        $this->assertStringContainsString('Check which categories the SC, PWD, NAAC and Solo Parent discounts cover', $html);
        // a cashier's branch is in Employees > Permissions, the system user's to change (core/Support::SYSTEM_ONLY)
        $this->assertStringNotContainsString('People who may sell but have no branch', $html, 'nora: not the owner\'s to fix');
        $this->assertStringContainsString('/items/categories"><span class="glyphicon glyphicon-badge-percent rpos-icon" aria-hidden="true"></span>', $html, 'each button its icon (#179)');
        $categories = (int) self::$db->query('SELECT COUNT(*) FROM expense_categories WHERE deleted = 0')->fetchColumn();
        $this->assertSame($categories === 0, str_contains($html, 'There is no expense category yet'));

        // the special discounts said to be right: that line goes, the others stay
        [$status, , $done] = self::request($owner, 'POST', 'items/cover_reviewed', ['csrf_token' => $token], true);
        $this->assertSame(200, $status);
        $this->assertStringContainsString('Home stops asking', $done);
        [, , $html] = self::request($owner, 'GET', 'home/checklist', [], true);
        $this->assertStringNotContainsString('Check which categories', $html);
        $this->assertStringContainsString(htmlspecialchars("This PC isn't one of the shop's BIR machines", ENT_QUOTES), $html);
    }

    /** #159: a new item's toast offers its next steps: its stock in, its label */
    public function testANewItemsToastOffersItsStockInAndItsLabel(): void
    {
        [$owner, $token] = self::sign_in('manager', 'manager-password');
        [, , $form] = self::request($owner, 'GET', 'items/view', [], true);
        $post = ['csrf_token' => $token];
        preg_match_all('/<input[^>]*\bname="([^"]+)"[^>]*>/', $form, $inputs, PREG_SET_ORDER);
        foreach ($inputs as [$tag, $name]) {
            if (preg_match('/type="(checkbox|radio|file|submit|button)"/', $tag) && !preg_match('/\bchecked\b/', $tag)) {
                continue;
            }
            preg_match('/\bvalue="([^"]*)"/', $tag, $value);
            $post[$name] = html_entity_decode($value[1] ?? '', ENT_QUOTES);
        }
        $post = array_merge($post, ['name' => 'SAMPLE Vitamin C', 'category' => 'MED', 'cost_price' => '5.00', 'unit_price' => '9.00', 'csrf_token' => $token]);
        unset($post['item_id']);
        [$status, $headers, $body] = self::request($owner, 'POST', 'items/save', $post, true);
        $toast = json_decode((string) ($headers['hx-trigger'] ?? '{}'), true)['rpos-toast'] ?? [];
        $this->assertSame('success', $toast['type'] ?? null, substr(strip_tags($body), 0, 300));
        $labels = array_column($toast['next'] ?? [], 'label');
        $this->assertSame(['Receive its stock', 'Print its label'], $labels);
        $id = (int) self::$db->query("SELECT item_id FROM items WHERE name = 'SAMPLE Vitamin C'")->fetchColumn();
        $this->assertSame([$id], $toast['next'][1]['ids']);
        $this->assertStringEndsWith('/barcodes/items', $toast['next'][1]['barcodes']);
    }

    /** #162: Certified Radiance through the web server: the tutorials watched, the exam, the badge, the certificate */
    public function testCertifiedRadianceFromTheWatchedTutorialsToTheExamAndItsCertificate(): void
    {
        [$owner, $token] = self::sign_in('manager', 'manager-password');
        $me = (int) self::$db->query("SELECT person_id FROM employees WHERE username = 'manager'")->fetchColumn();
        [$status, , $page] = self::request($owner, 'GET', 'certification');
        $this->assertSame(200, $status);
        $this->assertStringContainsString('Certified Radiance Cashier', $page);
        $this->assertStringContainsString('Watch all', $page, 'no exam before the tutorials');
        [$status] = self::request($owner, 'GET', 'certification/exam/cashier');
        $this->assertSame(302, $status, 'back to the page');

        foreach (\Radiance\Certification::ROLES['cashier'] as $id) {
            [$status] = self::request($owner, 'POST', 'certification/watched/' . $id, ['csrf_token' => $token], true);
            $this->assertSame(204, $status, $id);
        }
        $watched = (int) self::$db->query('SELECT COUNT(*) FROM rpos_tutorial_watched WHERE person_id = ' . $me)->fetchColumn();
        $this->assertGreaterThan(5, $watched);
        [, , $page] = self::request($owner, 'GET', 'certification');
        $this->assertStringContainsString('certification/exam/cashier', $page, 'Take the exam');

        [$status, , $exam] = self::request($owner, 'GET', 'certification/exam/cashier');
        $this->assertSame(200, $status);
        $this->assertSame(10, preg_match_all('/<legend>/', $exam));
        $attempt = (int) self::$db->query("SELECT attempt_id FROM rpos_cert_attempts WHERE person_id = $me AND role = 'cashier' ORDER BY attempt_id DESC LIMIT 1")->fetchColumn();
        $paper = json_decode((string) self::$db->query('SELECT questions FROM rpos_cert_attempts WHERE attempt_id = ' . $attempt)->fetchColumn(), true);
        $bank = [];
        foreach (\Radiance\Certification::bank()['cashier'] as $q) {
            $bank[$q['id']] = (int) $q['answer'];
        }
        $post = ['csrf_token' => $token];
        foreach ($paper as $item) {
            $post['answer[' . $item['id'] . ']'] = (string) array_search($bank[$item['id']], $item['order'], true);
        }
        [$status, , $result] = self::request($owner, 'POST', 'certification/submit/' . $attempt, $post);
        $this->assertSame(200, $status);
        $this->assertStringContainsString('10 of 10 right', $result);
        $this->assertStringContainsString('You passed', $result);
        [$status, , $cert] = self::request($owner, 'GET', 'certification/certificate/' . $me . '/cashier');
        $this->assertSame(200, $status);
        $this->assertStringContainsString('Certified Radiance Cashier', $cert);
        $this->assertStringContainsString('Limits Test', $cert, "the shop's name");

        // the badge on the people card, in Employees; kim sees no one else's certificate
        [, , $employees] = self::request($owner, 'GET', 'employees/search', [], true);
        $this->assertStringContainsString('rpos-cert-badge-cashier', $employees);
        [, , $card] = self::request($owner, 'GET', 'chat/person/' . $me, [], true);
        $this->assertStringContainsString('Certified Radiance Cashier', $card);
        [$kim] = self::sign_in('kim', 'kim-password');
        [$status] = self::request($kim, 'GET', 'certification/certificate/' . $me . '/cashier');
        $this->assertSame(404, $status);
    }

    public function testAPersonWithNoBranchIsRefusedTheRegisterWithWhoToAsk(): void
    {
        [$nora, $token] = self::sign_in('nora', 'nora-password');
        [$status, , $html] = self::request($nora, 'GET', 'sales');
        $this->assertSame(403, $status);
        $this->assertStringContainsString('no branch to sell from', $html);
        $this->assertStringContainsString(htmlspecialchars('Office > Employees'), $html);
        [$status, , $html] = self::request($nora, 'POST', 'sales/add', ['csrf_token' => $token, 'item' => '1'], true);
        $this->assertSame(403, $status);
        $this->assertStringContainsString('no branch to sell from', $html);
        $this->assertSame(0, (int) self::$db->query('SELECT COUNT(*) FROM sales WHERE employee_id = 7')->fetchColumn());

        // a screen she may not open says who gives it (#157)
        [$status, , $html] = self::request($nora, 'GET', 'items');
        $this->assertSame(403, $status);
        $this->assertStringContainsString('Ask the owner to give it to you', $html);

        // kim has the branch: the register opens
        [$kim] = self::sign_in('kim', 'kim-password');
        [$status, , $html] = self::request($kim, 'GET', 'sales');
        $this->assertSame(200, $status);
        $this->assertStringNotContainsString('no branch to sell from', $html);
    }
}

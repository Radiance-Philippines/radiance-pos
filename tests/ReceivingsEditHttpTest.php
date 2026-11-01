<?php
use PHPUnit\Framework\TestCase;

/*
 * A saved receiving's Edit dialog through the real app (#199, the JVM investigation, 2026-11-01): on a new shop, a
 * receiving made three days ago and one made an hour ago. The dialog, its Submit and Delete need "Change or delete
 * receivings" (receivings_edit, migrations/0033: given to the owner and admins); the Inventory job reads the report and
 * no longer sees Edit or opens it. Past 24 hours the date is read-only for anyone but the owner
 * or an admin (the Settings grant), and a changed date posted anyway is refused with nothing saved; the other fields
 * still save. Within 24 hours, and for the owner or an admin at any time, the date changes; the activity log says the
 * dates before and after, and the stock keeps the time it came in.
 */
require_once __DIR__ . '/../tools/new-shop.php';

final class ReceivingsEditHttpTest extends TestCase
{
    /** @var array{0: resource, 1: array}|null */
    private static ?array $server = null;
    private static string $slug = '';
    private static string $dir = '';
    private static int $port = 0;
    private static ?PDO $db = null;
    /** when the two receivings were made, the shop's time */
    private static string $old = '';
    private static string $fresh = '';

    public static function setUpBeforeClass(): void
    {
        if (!function_exists('proc_open') || !function_exists('curl_init')) {
            return;
        }
        self::$slug = 'rpos-recv-edit-test-' . bin2hex(random_bytes(3));
        self::$dir = dirname(__DIR__) . '/dev/tenants/' . self::$slug;
        mkdir(self::$dir, 0700, true);
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::$port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        file_put_contents(self::$dir . '/.env', 'BASE_URL=http://127.0.0.1:' . self::$port . '/' . self::$slug . "/\nENV=local\nDB_DRIVER=sqlite\n");
        rpos_new_shop_build(self::$dir . '/pos.sqlite', ['company' => 'Receiving Edit Test', 'address' => 'Bacolod', 'phone' => '', 'email' => '', 'location' => 'Lacson',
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
        self::$db = null;
        if (self::$server !== null) {
            proc_terminate(self::$server[0]);
            proc_close(self::$server[0]);
        }
        if (self::$dir !== '' && is_dir(self::$dir)) {
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::$dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($it as $f) {
                $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
            }
            rmdir(self::$dir);
        }
        foreach (glob(sys_get_temp_dir() . '/rpos-recv-edit-jar-*') ?: [] as $jar) {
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
     * clerk (3): receives at Lacson and was given "Change or delete receivings" by hand, without Settings; ivy (4): the
     * Inventory job at Lacson (the receivings report, no Edit); RECV 1 made three days ago, RECV 2 an hour ago, each one
     * line of item 1
     */
    private static function seed(PDO $db): void
    {
        $row = static function (string $table, array $values) use ($db): void {
            $db->prepare('INSERT INTO ' . $table . ' (' . implode(', ', array_keys($values)) . ') VALUES (' . implode(', ', array_fill(0, count($values), '?')) . ')')->execute(array_values($values));
        };
        $row('people', ['person_id' => 3, 'first_name' => 'Cora', 'last_name' => 'Clerk', 'phone_number' => '', 'email' => '', 'address_1' => '', 'address_2' => '', 'city' => '', 'state' => '', 'zip' => '', 'country' => '', 'comments' => '']);
        $row('employees', ['username' => 'clerk', 'password' => password_hash('clerk-password', PASSWORD_BCRYPT, ['cost' => 4]), 'person_id' => 3, 'deleted' => 0, 'hash_version' => 2, 'language' => '', 'language_code' => '']);
        foreach (self::clerk_grants() as $permission) {
            $row('grants', ['permission_id' => $permission, 'person_id' => 3, 'menu_group' => str_contains($permission, '_') ? '--' : 'home']);
        }
        $row('people', ['person_id' => 4, 'first_name' => 'Ivy', 'last_name' => 'Stock', 'phone_number' => '', 'email' => '', 'address_1' => '', 'address_2' => '', 'city' => '', 'state' => '', 'zip' => '', 'country' => '', 'comments' => '']);
        $row('employees', ['username' => 'inventory', 'password' => password_hash('ivy-password', PASSWORD_BCRYPT, ['cost' => 4]), 'person_id' => 4, 'deleted' => 0, 'hash_version' => 2, 'language' => '', 'language_code' => '']);
        foreach (['home', 'office', 'items', 'items_stock', 'item_kits', 'receivings', 'receivings_stock', 'receivings_change_price', 'suppliers', 'notices', 'reports', 'reports_inventory', 'reports_items', 'reports_receivings', 'reports_suppliers'] as $permission) {
            $row('grants', ['permission_id' => $permission, 'person_id' => 4, 'menu_group' => str_contains($permission, '_') ? '--' : 'home']);
        }
        $row('items', ['item_id' => 1, 'name' => 'Gauze', 'category' => 'MED', 'description' => '', 'cost_price' => 500, 'unit_price' => 900, 'allow_alt_description' => 0, 'is_serialized' => 0, 'stock_type' => 0, 'item_type' => 0, 'deleted' => 0]);
        $row('item_quantities', ['item_id' => 1, 'location_id' => 1, 'quantity' => 20000]);
        $tz = new DateTimeZone('Asia/Manila');
        self::$old = (new DateTimeImmutable('-3 days', $tz))->format('Y-m-d H:i:s');
        self::$fresh = (new DateTimeImmutable('-1 hour', $tz))->format('Y-m-d H:i:s');
        foreach ([1 => self::$old, 2 => self::$fresh] as $id => $at) {
            $row('receivings', ['receiving_id' => $id, 'receiving_time' => $at, 'supplier_id' => null, 'employee_id' => 3, 'comment' => '', 'payment_type' => 'Cash', 'reference' => 'DR-' . $id]);
            $row('receivings_items', ['receiving_id' => $id, 'item_id' => 1, 'description' => '', 'serialnumber' => '', 'line' => 1, 'quantity_purchased' => 10000, 'item_cost_price' => 500,
                'item_unit_price' => 900, 'discount' => 0, 'discount_type' => 0, 'item_location' => 1, 'receiving_quantity' => 1000]);
            $row('inventory', ['trans_items' => 1, 'trans_user' => 3, 'trans_date' => $at, 'trans_comment' => 'RECV ' . $id, 'trans_location' => 1, 'trans_inventory' => 10000]);
        }
    }

    /** @return list<string> */
    private static function clerk_grants(): array
    {
        return ['home', 'receivings', 'receivings_stock', 'receivings_edit', 'reports', 'reports_receivings'];
    }

    /** @return array{0: int, 1: string, 2: array<string, string>} */
    private static function request(string $jar, string $method, string $path, array $post = []): array
    {
        $ch = curl_init('http://127.0.0.1:' . self::$port . '/' . self::$slug . '/' . $path);
        $headers = [];
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar,
            CURLOPT_HTTPHEADER => ['HX-Request: true'],
            CURLOPT_HEADERFUNCTION => static function ($ch, string $h) use (&$headers): int {
                $p = strpos($h, ':');
                if ($p !== false) {
                    $headers[strtolower(trim(substr($h, 0, $p)))] = trim(substr($h, $p + 1));
                }

                return strlen($h);
            }] + ($method === 'POST' ? [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($post)] : []));
        $out = (string) curl_exec($ch);

        return [(int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), html_entity_decode($out, ENT_QUOTES), $headers];
    }

    /** @return array{0: string, 1: string} the cookie jar and the CSRF token */
    private static function sign_in(string $username, string $password): array
    {
        $jar = sys_get_temp_dir() . '/rpos-recv-edit-jar-' . bin2hex(random_bytes(4));
        [, $page] = self::request($jar, 'GET', 'login');
        preg_match('/name="csrf_token" value="([0-9a-f]+)"/', $page, $m);
        [$status] = self::request($jar, 'POST', 'login/submit', ['username' => $username, 'password' => $password, 'csrf_token' => $m[1] ?? '']);
        TestCase::assertSame(302, $status, 'signed in as ' . $username);
        [, $page] = self::request($jar, 'GET', 'home');
        preg_match('/<meta name="csrf-token" content="([0-9a-f]+)"/', $page, $m);

        return [$jar, $m[1] ?? ''];
    }

    /** The dialog's fields as it drew them, ready to post back */
    private static function fields(string $form, string $csrf): array
    {
        $value = static function (string $name) use ($form): string {
            preg_match('/<input type="(?:text|hidden)" name="' . $name . '"[^>]*value="([^"]*)"/', $form, $m);

            return $m[1] ?? '';
        };
        preg_match('/<option value="(\d+)" selected/', $form, $employee);

        return ['csrf_token' => $csrf, 'rpos_action' => 'submit', 'date' => $value('date'), 'supplier_name' => $value('supplier_name'), 'supplier_id' => $value('supplier_id'),
            'reference' => $value('reference'), 'employee_id' => $employee[1] ?? '', 'comment' => ''];
    }

    private static function shown(string $at): string
    {
        return date('m/d/Y h:i:s A', strtotime($at));
    }

    /** @return array<string, mixed> */
    private static function receiving(int $id): array
    {
        return self::$db->query('SELECT receiving_time, comment, reference FROM receivings WHERE receiving_id = ' . $id)->fetch(PDO::FETCH_ASSOC);
    }

    private static function stock_time(int $id): string
    {
        return (string) self::$db->query("SELECT trans_date FROM inventory WHERE trans_comment = 'RECV $id'")->fetchColumn();
    }

    public function test_the_owner_and_admins_are_given_it_and_the_inventory_job_never_edits_or_deletes(): void
    {
        date_default_timezone_set('Asia/Manila');
        // migrations/0033 on the new shop: a Receivings permission, given to those holding Settings (super 1, the admin 2)
        $this->assertSame([['receivings_edit', 'receivings', null]], self::$db->query("SELECT permission_id, module_id, location_id FROM permissions WHERE permission_id = 'receivings_edit'")->fetchAll(PDO::FETCH_NUM));
        $this->assertSame([1, 2, 3], array_map('intval', self::$db->query("SELECT person_id FROM grants WHERE permission_id = 'receivings_edit' ORDER BY person_id")->fetchAll(PDO::FETCH_COLUMN)), 'the owner and admin, and the clerk given it by hand');
        $this->assertSame([2], array_map('intval', self::$db->query("SELECT g.person_id FROM grants g WHERE g.permission_id = 'config' AND g.person_id > 1 ORDER BY g.person_id")->fetchAll(PDO::FETCH_COLUMN)));

        [$jar, $csrf] = self::sign_in('inventory', 'ivy-password');
        // the dialog, its Submit, its Delete and the list's Delete: refused, with what to ask for; nothing changes
        [$status, $out, $headers] = self::request($jar, 'GET', 'receivings/edit/1');
        $this->assertSame(403, $status);
        $this->assertStringContainsString('Change or delete receivings', json_decode($headers['hx-trigger'] ?? '{}', true)['rpos-toast']['message'] ?? '', $out);
        $this->assertStringNotContainsString('receivings_edit_form', $out);
        $before = self::receiving(1);
        [$status] = self::request($jar, 'POST', 'receivings/save/1', ['csrf_token' => $csrf, 'rpos_action' => 'submit', 'date' => self::shown(self::$old), 'supplier_id' => '', 'employee_id' => '4', 'comment' => 'mine now', 'reference' => 'DR-1']);
        $this->assertSame(403, $status);
        [$status] = self::request($jar, 'POST', 'receivings/save/2', ['csrf_token' => $csrf, 'rpos_action' => 'delete']);
        $this->assertSame(403, $status);
        [$status] = self::request($jar, 'POST', 'receivings/delete', ['csrf_token' => $csrf, 'ids' => ['1', '2']]);
        $this->assertSame(403, $status);
        $this->assertSame($before, self::receiving(1));
        $this->assertSame(2, (int) self::$db->query('SELECT COUNT(*) FROM receivings WHERE receiving_id IN (1, 2)')->fetchColumn(), 'nothing deleted');
        $this->assertSame(0, (int) self::$db->query("SELECT COUNT(*) FROM inventory WHERE trans_comment LIKE 'Deleting receiving %'")->fetchColumn(), 'no stock went back out');
        // and the Receivings screen itself still opens for receiving
        [$status] = self::request($jar, 'GET', 'receivings');
        $this->assertSame(200, $status);
    }

    public function test_the_receivings_report_shows_edit_only_with_the_grant(): void
    {
        if (!is_executable(dirname(__DIR__) . '/bin/rpos-report')) {
            $this->markTestSkipped('no report engine at bin/rpos-report');
        }
        date_default_timezone_set('Asia/Manila');
        // Detailed Receivings opens for the Inventory job, without the Edit link; the admin's has it
        $report = 'reports/detailed_receivings/' . date('Y-m-d', strtotime('-10 days')) . '/' . date('Y-m-d', strtotime('+1 day')) . '/all/all/0';
        [$jar] = self::sign_in('inventory', 'ivy-password');
        [$status, $page] = self::request($jar, 'GET', $report);
        $this->assertSame(200, $status, $page);
        $this->assertStringContainsString('DR-1', $page, 'the report lists the receivings');
        $this->assertStringNotContainsString('receivings/edit/', $page);
        [$admin] = self::sign_in('manager', 'manager-password');
        [$status, $page] = self::request($admin, 'GET', $report);
        $this->assertSame(200, $status, $page);
        $this->assertStringContainsString('receivings/edit/1', $page);
    }

    public function test_past_24_hours_only_the_owner_or_an_admin_changes_the_date(): void
    {
        date_default_timezone_set('Asia/Manila');
        [$jar, $csrf] = self::sign_in('clerk', 'clerk-password');
        // three days old: the date is read-only for the clerk, and the dialog says why
        [$status, $form] = self::request($jar, 'GET', 'receivings/edit/1');
        $this->assertSame(200, $status, $form);
        $this->assertMatchesRegularExpression('/name="date" id="datetime" value="' . preg_quote(self::shown(self::$old), '/') . '"[^>]* readonly/', $form);
        $this->assertStringContainsString('Locked: this receiving was made more than 24 hours ago, so only the owner or an admin can change its date.', $form);

        // a changed date posted anyway: refused, and nothing else is saved either
        $post = self::fields($form, $csrf);
        [$status, $out] = self::request($jar, 'POST', 'receivings/save/1', ['date' => self::shown(date('Y-m-d H:i:s', strtotime(self::$old . ' -10 days'))), 'comment' => 'moved back'] + $post);
        $this->assertSame(200, $status);
        $this->assertStringContainsString('Nothing was saved: this receiving was made more than 24 hours ago', $out);
        $this->assertSame(['receiving_time' => self::$old, 'comment' => '', 'reference' => 'DR-1'], self::receiving(1));

        // the date as drawn, a new remark: saved, the date to the second as it was
        [, $out, $headers] = self::request($jar, 'POST', 'receivings/save/1', ['comment' => 'checked the DR'] + $post);
        $this->assertStringContainsString('rpos-receivings-saved', $headers['hx-trigger'] ?? '', $out);
        $this->assertSame(['receiving_time' => self::$old, 'comment' => 'checked the DR', 'reference' => 'DR-1'], self::receiving(1));

        // the owner or an admin (the Settings grant): the box is open, the dialog says the log keeps it
        [$jar2, $csrf2] = self::sign_in('manager', 'manager-password');
        [, $form] = self::request($jar2, 'GET', 'receivings/edit/1');
        $this->assertDoesNotMatchRegularExpression('/name="date"[^>]* readonly/', $form);
        $this->assertStringContainsString('the activity log keeps the date before and after', $form);
        $moved = date('Y-m-d H:i:s', strtotime(self::$old . ' -2 days'));
        [, $out, $headers] = self::request($jar2, 'POST', 'receivings/save/1', ['date' => self::shown($moved), 'comment' => 'checked the DR'] + self::fields($form, $csrf2));
        $this->assertStringContainsString('rpos-receivings-saved', $headers['hx-trigger'] ?? '', $out);
        $this->assertSame($moved, self::receiving(1)['receiving_time']);
        $this->assertSame(self::$old, self::stock_time(1), 'the stock keeps the time it came in');
        $log = self::$db->query("SELECT person_id, summary, before_json, after_json FROM rpos_activity WHERE action = 'receiving.changed' ORDER BY activity_id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        $this->assertSame(2, (int) $log['person_id']);
        $this->assertSame('RECV 1 · date ' . self::$old . ' → ' . $moved, $log['summary']);
        $this->assertSame(['receiving_time' => self::$old], json_decode((string) $log['before_json'], true));
        $this->assertSame(['receiving_time' => $moved], json_decode((string) $log['after_json'], true));
    }

    public function test_within_24_hours_the_date_changes_and_the_stock_keeps_its_time(): void
    {
        date_default_timezone_set('Asia/Manila');
        [$jar, $csrf] = self::sign_in('clerk', 'clerk-password');
        [, $form] = self::request($jar, 'GET', 'receivings/edit/2');
        $this->assertDoesNotMatchRegularExpression('/name="date"[^>]* readonly/', $form);
        $this->assertStringNotContainsString('more than 24 hours ago', $form);
        $earlier = date('Y-m-d H:i:s', strtotime(self::$fresh . ' -3 hours'));
        [, $out, $headers] = self::request($jar, 'POST', 'receivings/save/2', ['date' => self::shown($earlier)] + self::fields($form, $csrf));
        $this->assertStringContainsString('rpos-receivings-saved', $headers['hx-trigger'] ?? '', $out);
        $this->assertSame($earlier, self::receiving(2)['receiving_time']);
        $this->assertSame(self::$fresh, self::stock_time(2), 'the stock keeps the time it came in');
        $this->assertSame('RECV 2 · date ' . self::$fresh . ' → ' . $earlier, self::$db->query("SELECT summary FROM rpos_activity WHERE action = 'receiving.changed' AND what_id = '2' ORDER BY activity_id DESC LIMIT 1")->fetchColumn());
    }
}

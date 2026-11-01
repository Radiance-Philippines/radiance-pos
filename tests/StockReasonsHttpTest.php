<?php
use PHPUnit\Framework\TestCase;

/*
 * Update stock's reason through the real app (#199, modules/items/Stock_reasons.php): on a new shop with Gauze at 20
 * in Lacson, the dialog asks for a reason (grouped by the way it moves the stock) beside the remarks; a change with no
 * reason, Other with no remarks, a cut reason on an add and Over on a cut come back with what to fix and change
 * nothing; a change with its reason saves "<reason>: <remarks>" as the stock move's comment and moves the stock.
 */
require_once __DIR__ . '/../tools/new-shop.php';

final class StockReasonsHttpTest extends TestCase
{
    /** @var array{0: resource, 1: array}|null */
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
        self::$slug = 'rpos-stock-reasons-test-' . bin2hex(random_bytes(3));
        self::$dir = dirname(__DIR__) . '/dev/tenants/' . self::$slug;
        mkdir(self::$dir, 0700, true);
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::$port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        file_put_contents(self::$dir . '/.env', 'BASE_URL=http://127.0.0.1:' . self::$port . '/' . self::$slug . "/\nENV=local\nDB_DRIVER=sqlite\n");
        rpos_new_shop_build(self::$dir . '/pos.sqlite', ['company' => 'Stock Reasons Test', 'address' => 'Bacolod', 'phone' => '', 'email' => '', 'location' => 'Lacson',
            'admin_username' => 'manager', 'admin_password_hash' => password_hash('manager-password', PASSWORD_BCRYPT, ['cost' => 4])], dirname(__DIR__));
        $db = new PDO('sqlite:' . self::$dir . '/pos.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $db->exec("UPDATE app_config SET value = 'en-US' WHERE key = 'language_code'");
        $db->exec("UPDATE app_config SET value = 'english' WHERE key = 'language'");
        self::$db = $db;
        $db->exec("INSERT INTO items (item_id, name, category, description, cost_price, unit_price, allow_alt_description, is_serialized, stock_type, item_type, deleted) VALUES (1, 'Gauze', 'MED', '', 500, 900, 0, 0, 0, 0, 0)");
        $db->exec('INSERT INTO item_quantities (item_id, location_id, quantity) VALUES (1, 1, 20000)');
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
        foreach (glob(sys_get_temp_dir() . '/rpos-stock-reasons-jar-*') ?: [] as $jar) {
            @unlink($jar);
        }
    }

    protected function setUp(): void
    {
        if (self::$server === null) {
            $this->markTestSkipped('needs proc_open and curl');
        }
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
        $jar = sys_get_temp_dir() . '/rpos-stock-reasons-jar-' . bin2hex(random_bytes(4));
        [, $page] = self::request($jar, 'GET', 'login');
        preg_match('/name="csrf_token" value="([0-9a-f]+)"/', $page, $m);
        [$status] = self::request($jar, 'POST', 'login/submit', ['username' => $username, 'password' => $password, 'csrf_token' => $m[1] ?? '']);
        TestCase::assertSame(302, $status, 'signed in as ' . $username);
        [, $page] = self::request($jar, 'GET', 'home');
        preg_match('/<meta name="csrf-token" content="([0-9a-f]+)"/', $page, $m);

        return [$jar, $m[1] ?? ''];
    }

    private static function stock(): int
    {
        return (int) self::$db->query('SELECT quantity FROM item_quantities WHERE item_id = 1 AND location_id = 1')->fetchColumn();
    }

    private static function moves(): int
    {
        return (int) self::$db->query('SELECT COUNT(*) FROM inventory WHERE trans_items = 1')->fetchColumn();
    }

    public function test_update_stock_needs_its_reason_and_saves_it_with_the_remarks(): void
    {
        [$jar, $csrf] = self::sign_in('manager', 'manager-password');
        [$status, $form] = self::request($jar, 'GET', 'items/inventory/1');
        $this->assertSame(200, $status, $form);
        foreach (['<select name="reason" id="reason"', '<option value="" selected>Pick a reason</option>', '<optgroup label="Taking stock out (−)">', '<option value="lacking">Lacking (count short)</option>',
            '<optgroup label="Adding stock (+)">', '<option value="over">Over (count surplus)</option>', '<optgroup label="Either way">', '<option value="other">Other (write what happened)</option>',
            'Remarks are optional, except for Other.'] as $needle) {
            $this->assertStringContainsString($needle, $form, $needle);
        }
        $post = static fn (array $fields): array => $fields + ['csrf_token' => $csrf, 'stock_location' => '1', 'newquantity' => '-2', 'reason' => '', 'trans_comment' => ''];
        $before = self::moves();
        foreach ([
            [[], 'Pick the reason for this change.'],
            [['reason' => 'manual'], 'Pick the reason for this change.'],
            [['reason' => 'other', 'trans_comment' => '  '], 'Other: write what happened in Remarks.'],
            [['reason' => 'lacking', 'newquantity' => '+2'], 'That reason takes stock out: put a minus (−) before the amount, or pick another reason.'],
            [['reason' => 'over'], 'Over adds stock: take the minus (−) off the amount, or pick another reason.'],
            [['reason' => 'expired', 'trans_comment' => str_repeat('x', 256)], 'Remarks are too long (255 characters at most).'],
        ] as [$fields, $message]) {
            [$status, $out, $headers] = self::request($jar, 'POST', 'items/save_inventory/1', $post($fields));
            $this->assertSame(200, $status);
            $this->assertStringContainsString($message, $out, json_encode($fields));
            $this->assertStringNotContainsString('rpos-dialog-close', $headers['hx-trigger'] ?? '');
        }
        $this->assertSame([20000, $before], [self::stock(), self::moves()], 'nothing changed');
        // the reason kept on the form sent back
        [, $out] = self::request($jar, 'POST', 'items/save_inventory/1', $post(['reason' => 'lacking', 'newquantity' => '+2']));
        $this->assertStringContainsString('<option value="lacking" selected>', $out);

        // with its reason: saved, "<reason>: <remarks>", the stock moved
        [, $out, $headers] = self::request($jar, 'POST', 'items/save_inventory/1', $post(['reason' => 'lacking', 'trans_comment' => 'shelf count, 2 short']));
        $this->assertStringContainsString('rpos-dialog-close', $headers['hx-trigger'] ?? '', $out);
        $this->assertSame(18000, self::stock());
        $row = self::$db->query('SELECT trans_comment, trans_inventory, trans_user FROM inventory WHERE trans_items = 1 ORDER BY trans_id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
        $this->assertSame(['Lacking: shelf count, 2 short', -2000, 2], [$row['trans_comment'], (int) $row['trans_inventory'], (int) $row['trans_user']]);
        // Over on an add, no remarks: the reason alone
        self::request($jar, 'POST', 'items/save_inventory/1', $post(['reason' => 'over', 'newquantity' => '3']));
        $this->assertSame([21000, 'Over'], [self::stock(), self::$db->query('SELECT trans_comment FROM inventory WHERE trans_items = 1 ORDER BY trans_id DESC LIMIT 1')->fetchColumn()]);
        $this->assertSame(0, (int) self::$db->query("SELECT COUNT(*) FROM inventory WHERE trans_comment IN ('', 'Manual Edit of Quantity')")->fetchColumn());
    }
}

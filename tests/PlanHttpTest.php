<?php
use PHPUnit\Framework\TestCase;

/*
 * The free plan (owner, 2026-12-07: "payagan ang free tier na limited lang ang free"; core/Plan) through the real app: two
 * throwaway shops served by `php -S` with dev/router.php, the plan file written where the signup writes it (the
 * radiance-pos home's run/plans/<slug>.json, dev/ here). The free shop: the core only, 300 items and 500 sales a month
 * (a new item and a sale refused, plainly, nothing written), no apps (sync/pair 402 plan_free), no BIR pages, and every receipt
 * says it is not an official receipt. The other shop has NO plan file (every shop that exists today): all of it unchanged.
 */
require_once __DIR__ . '/../tools/new-shop.php';

final class PlanHttpTest extends TestCase
{
    private static ?array $server = null;
    private static string $free = '';
    private static string $paid = '';
    private static int $port = 0;
    private static string $repo = '';
    /** @var array<string, array{0: string, 1: string}> cookie jar and CSRF token by slug */
    private static array $jars = [];

    public static function setUpBeforeClass(): void
    {
        if (!function_exists('proc_open') || !function_exists('curl_init')) {
            return;
        }
        self::$repo = dirname(__DIR__);
        $tag = bin2hex(random_bytes(3));
        self::$free = 'rpos-plan-free-' . $tag;
        self::$paid = 'rpos-plan-paid-' . $tag;
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::$port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        foreach ([self::$free, self::$paid] as $slug) {
            self::cli(['make-shop', $slug, (string) self::$port]);
        }
        @mkdir(self::$repo . '/dev/run/plans', 0775, true);
        self::plan(self::$free, 'free');
        self::$server = [proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . self::$port, self::$repo . '/dev/router.php'],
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
        foreach ([self::$free, self::$paid] as $slug) {
            if ($slug === '') {
                continue;
            }
            @unlink(\Radiance\Plan::file(self::$repo . '/dev', $slug));
            foreach (array_merge([self::dir($slug)], glob(self::$repo . '/dev/run/*/' . $slug) ?: []) as $dir) {
                if (is_dir($dir)) {
                    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
                    foreach ($it as $f) {
                        $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
                    }
                    rmdir($dir);
                }
            }
            foreach (glob(self::$repo . '/dev/run/*/' . $slug . '*') ?: [] as $file) {
                is_file($file) && unlink($file);
            }
        }
        foreach (glob(sys_get_temp_dir() . '/rpos-plan-jar-*') ?: [] as $jar) {
            @unlink($jar);
        }
    }

    protected function setUp(): void
    {
        if (self::$server === null) {
            $this->markTestSkipped('needs proc_open and curl');
        }
    }

    private static function dir(string $slug): string
    {
        return self::$repo . '/dev/tenants/' . $slug;
    }

    /** The plan file of a shop, written as the signup writes it (a .tmp, then rename) */
    private static function plan(string $slug, string $plan): void
    {
        $file = \Radiance\Plan::file(self::$repo . '/dev', $slug);
        $tmp = dirname($file) . '/.' . $slug . '.json.tmp';
        file_put_contents($tmp, json_encode(['v' => 1, 'plan' => $plan, 'at' => time()]));
        chmod($tmp, 0644);
        rename($tmp, $file);
    }

    private static function cli(array $args): mixed
    {
        $p = proc_open(array_merge([PHP_BINARY, self::$repo . '/dev/sync-e2e.php'], $args), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        $code = proc_close($p);
        TestCase::assertSame(0, $code, 'sync-e2e ' . implode(' ', $args) . ': ' . $err . $out);

        return json_decode((string) $out, true);
    }

    private static function pdo(string $slug): PDO
    {
        $pdo = new PDO('sqlite:' . self::dir($slug) . '/pos.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        $pdo->exec('PRAGMA busy_timeout = 20000');

        return $pdo;
    }

    private static function tally(string $slug, string $sql): int
    {
        return (int) self::pdo($slug)->query($sql)->fetchColumn();
    }

    /** @return array{0: int, 1: array<string, string>, 2: string} */
    private static function request(string $jar, string $method, string $path, array $post = [], bool $htmx = false, ?string $slug = null): array
    {
        $ch = curl_init('http://127.0.0.1:' . self::$port . '/' . ($slug ?? self::$free) . '/' . $path);
        $got = [];
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $htmx ? ['HX-Request: true'] : [],
            CURLOPT_HEADERFUNCTION => function ($ch, $h) use (&$got) {
                $p = strpos($h, ':');
                if ($p !== false) {
                    $got[strtolower(trim(substr($h, 0, $p)))] = trim(substr($h, $p + 1));
                }

                return strlen($h);
            },
        ] + ($method === 'POST' ? [CURLOPT_POSTFIELDS => http_build_query($post)] : []));
        $out = (string) curl_exec($ch);

        return [(int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), $got, $out];
    }

    /** The owner signed in on a shop, once: [cookie jar, CSRF token] */
    private static function owner(string $slug): array
    {
        if (isset(self::$jars[$slug])) {
            return self::$jars[$slug];
        }
        $jar = sys_get_temp_dir() . '/rpos-plan-jar-' . bin2hex(random_bytes(4));
        [, , $page] = self::request($jar, 'GET', 'login', [], false, $slug);
        preg_match('/name="csrf_token" value="([0-9a-f]+)"/', $page, $m);
        [$status] = self::request($jar, 'POST', 'login/submit', ['username' => 'manager', 'password' => 'manager-password', 'csrf_token' => $m[1] ?? ''], false, $slug);
        TestCase::assertSame(302, $status, 'the owner signed in on ' . $slug);
        [, , $page] = self::request($jar, 'GET', 'home', [], false, $slug);
        preg_match('/<meta name="csrf-token" content="([0-9a-f]+)"/', $page, $m);

        return self::$jars[$slug] = [$jar, $m[1] ?? ''];
    }

    /** @return array{message?: string, type?: string} */
    private static function toast(array $headers): array
    {
        return (array) (json_decode($headers['hx-trigger'] ?? '{}', true)['rpos-toast'] ?? []);
    }

    /** Items made up to $n at the shop (copies of its first one, each with its own name) */
    private static function fill_items(string $slug, int $n): void
    {
        $pdo = self::pdo($slug);
        $pdo->exec('BEGIN IMMEDIATE');
        $have = (int) $pdo->query('SELECT COUNT(*) FROM items WHERE deleted = 0')->fetchColumn();
        $copy = $pdo->prepare("INSERT INTO items (name, category, cost_price, unit_price, allow_alt_description, is_serialized) VALUES (?, 'FILL', 100, 200, 0, 0)");
        for ($i = $have; $i < $n; $i++) {
            $copy->execute(['Fill item ' . $i]);
        }
        $pdo->exec('COMMIT');
    }

    /** Sales made up to $n this month (completed, no rows: only what the limit counts) */
    private static function fill_sales(string $slug, int $n): void
    {
        $pdo = self::pdo($slug);
        $pdo->exec('BEGIN IMMEDIATE');
        $month = (new DateTimeImmutable('first day of this month 00:00:00', new DateTimeZone(\Radiance\Plan::TZ)))->modify('+1 minute')->format('Y-m-d H:i:s');
        $have = (int) $pdo->query("SELECT COUNT(*) FROM sales WHERE sale_time >= '" . $month . "'")->fetchColumn();
        $insert = $pdo->prepare("INSERT INTO sales (sale_time, employee_id, sale_status, sale_type) VALUES (?, 2, 0, 0)");
        for ($i = $have; $i < $n; $i++) {
            $insert->execute([$month]);
        }
        $pdo->exec('COMMIT');
    }

    /** One item rung up and paid in cash at the owner's register: the page's status, headers and body of Complete */
    private static function sell(string $slug): array
    {
        [$owner, $csrf] = self::owner($slug);
        self::request($owner, 'POST', 'sales/add', ['csrf_token' => $csrf, 'item' => '1'], true, $slug);
        [$status, , $body] = self::request($owner, 'POST', 'sales/add_payment', ['csrf_token' => $csrf, 'payment_type' => 'Cash', 'amount_tendered' => '1000'], true, $slug);
        TestCase::assertSame(200, $status);
        TestCase::assertStringContainsString('id="finish_sale_button"', $body, 'Complete is offered on ' . $slug);

        return self::request($owner, 'POST', 'sales/complete', ['csrf_token' => $csrf, 'return_receipt' => '', 'return_reason' => '', 'return_text' => ''], true, $slug);
    }

    public function test_a_shop_without_a_plan_file_is_unchanged(): void
    {
        [$owner] = self::owner(self::$paid);
        [, , $home] = self::request($owner, 'GET', 'home', [], false, self::$paid);
        $this->assertStringNotContainsString('rpos-home-plan', $home);
        $this->assertNotSame(403, self::request($owner, 'GET', 'giftcards', [], false, self::$paid)[0], 'a feature stays on');
        $this->assertNotSame(403, self::request($owner, 'GET', 'item_kits', [], false, self::$paid)[0]);
        $this->assertSame(200, self::request($owner, 'GET', 'reports', [], false, self::$paid)[0]);
        $this->assertNotSame(403, self::request($owner, 'GET', 'reports/bir/sales_summary', [], false, self::$paid)[0], 'BIR stays on');
        // it takes a device, as before
        $code = self::cli(['pair-code', self::$paid])['code'];
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        [$status, $r] = self::pair($key, $code, self::$paid);
        $this->assertSame(200, $status, json_encode($r));
        // sells past 300 items and 500 sales
        self::fill_items(self::$paid, 305);
        self::fill_sales(self::$paid, 505);
        [$status, $headers] = self::sell(self::$paid);
        $this->assertContains($status, [204, 200, 302], 'a sale at 505 this month');
        $this->assertStringContainsString('sales/receipt/', $headers['hx-redirect'] ?? '', 'the receipt follows');
        [, , $receipt] = self::request($owner, 'GET', 'sales/receipt/' . (self::tally(self::$paid, 'SELECT MAX(sale_id) FROM sales')), [], false, self::$paid);
        $this->assertStringNotContainsString('not an official receipt', $receipt);
        $this->assertGreaterThanOrEqual(305, self::tally(self::$paid, 'SELECT COUNT(*) FROM items WHERE deleted = 0'));
    }

    /** A device's pair request, signed as the device signs it: [status, JSON answer or raw body] */
    private static function pair(\OpenSSLAsymmetricKey $key, string $code, string $slug): array
    {
        $public = preg_replace('/-----[^-]+-----|\s/', '', openssl_pkey_get_details($key)['key']);
        $body = json_encode(['code' => $code, 'public_key' => $public, 'key_store' => 'tpm', 'name' => 'PLAN', 'platform' => 'android', 'app_version' => '0.1.0', 'schema' => 41], JSON_UNESCAPED_SLASHES);
        $uri = '/' . $slug . '/sync/pair';
        $time = time();
        openssl_sign("POST\n" . $uri . "\n" . $time . "\n" . hash('sha256', $body) . "\n", $sig, $key, OPENSSL_ALGO_SHA256);
        $ch = curl_init('http://127.0.0.1:' . self::$port . $uri);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_CUSTOMREQUEST => 'POST', CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-Rpos-Device: 0', 'X-Rpos-Time: ' . $time, 'X-Rpos-Sig: ' . base64_encode($sig)]]);
        $out = (string) curl_exec($ch);
        $decoded = json_decode($out, true);

        return [(int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), is_array($decoded) ? $decoded : $out];
    }

    public function test_a_free_shop_has_the_core_only_and_says_what_it_has_used(): void
    {
        [$owner] = self::owner(self::$free);
        [$status, , $home] = self::request($owner, 'GET', 'home');
        $this->assertSame(200, $status);
        $this->assertStringContainsString('id="rpos-home-plan"', $home, 'the free plan notice');
        $this->assertStringContainsString('Free plan', $home);
        $this->assertMatchesRegularExpression('/Items \d+ of 300/', strip_tags($home));
        $this->assertMatchesRegularExpression('/Sales this month \d+ of 500/', strip_tags($home));
        $this->assertStringContainsString('mailto:hello@radianceph.com?subject=Full%20plan', $home);
        foreach (['giftcards', 'item_kits', 'expenses', 'notices', 'chat', 'refer', 'timesheet', 'orders'] as $page) {
            [$status, , $body] = self::request($owner, 'GET', $page);
            $this->assertSame(403, $status, $page);
            $this->assertStringContainsString('Not in this shop', $body, $page);
        }
        foreach (['items', 'sales', 'reports', 'cashups', 'employees', 'config', 'receivings'] as $page) {
            $this->assertNotSame(403, self::request($owner, 'GET', $page)[0], $page . ' is the core');
        }
        // no BIR pages, no BIR badge
        foreach (['reports/bir/sales_summary', 'reports/bir/z_reading'] as $page) {
            [$status, , $body] = self::request($owner, 'GET', $page);
            $this->assertSame(403, $status, $page);
            $this->assertStringContainsString('BIR books and readings', $body, $page);
        }
        $this->assertStringNotContainsString('BIR Compliant', $home);
        $this->assertStringNotContainsString('bir/sales_summary', self::request($owner, 'GET', 'reports')[2], 'the BIR books are not listed in Reports');
    }

    public function test_a_free_shops_receipt_is_not_an_official_receipt(): void
    {
        [$owner] = self::owner(self::$free);
        [$status, $headers] = self::sell(self::$free);
        $this->assertContains($status, [204, 200, 302]);
        $url = $headers['hx-redirect'] ?? '';
        $this->assertStringContainsString('sales/receipt/', $url);
        [$status, , $receipt] = self::request($owner, 'GET', substr($url, (int) strpos($url, 'sales/receipt/')));
        $this->assertSame(200, $status);
        $this->assertStringContainsString('This is not an official receipt.', $receipt);
        $this->assertStringContainsString('id="sale_not_official"', $receipt);
    }

    public function test_a_free_shop_takes_no_new_item_past_300(): void
    {
        [$owner, $csrf] = self::owner(self::$free);
        self::fill_items(self::$free, 299);
        [, , $form] = self::request($owner, 'GET', 'items/view', [], true);
        $post = ['csrf_token' => $csrf];
        preg_match_all('/<input[^>]*\bname="([^"]+)"[^>]*>/', $form, $inputs, PREG_SET_ORDER);
        foreach ($inputs as [$tag, $name]) {
            if (preg_match('/type="(checkbox|radio|file|submit|button)"/', $tag) && !preg_match('/\bchecked\b/', $tag)) {
                continue;
            }
            preg_match('/\bvalue="([^"]*)"/', $tag, $value);
            $post[$name] = html_entity_decode($value[1] ?? '', ENT_QUOTES);
        }
        unset($post['item_id']);
        $new = static fn (string $name): array => array_merge($post, ['name' => $name, 'category' => 'MED', 'cost_price' => '5.00', 'unit_price' => '9.00', 'csrf_token' => $csrf]);

        // the 300th fits
        [, $headers, $body] = self::request($owner, 'POST', 'items/save', $new('Plan item 300'), true);
        $this->assertSame('success', self::toast($headers)['type'] ?? null, substr(strip_tags($body), 0, 300));
        $this->assertSame(300, self::tally(self::$free, 'SELECT COUNT(*) FROM items WHERE deleted = 0'));
        // the 301st is refused, plainly, and nothing is written
        [, $headers, $body] = self::request($owner, 'POST', 'items/save', $new('Plan item 301'), true);
        $toast = self::toast($headers);
        $this->assertSame('warning', $toast['type'] ?? null, substr(strip_tags($body), 0, 300));
        $this->assertSame('Free plan: up to 300 items. Talk to Radiance to move to the full plan.', $toast['message'] ?? null);
        $this->assertStringContainsString('up to 300 items', $body, 'the form says it too');
        $this->assertSame(300, self::tally(self::$free, 'SELECT COUNT(*) FROM items WHERE deleted = 0'));
        $this->assertSame(0, self::tally(self::$free, "SELECT COUNT(*) FROM items WHERE name = 'Plan item 301'"));
        // nothing hidden or deleted: only new ones are refused
        $this->assertSame(0, self::tally(self::$free, 'SELECT COUNT(*) FROM items WHERE deleted = 1'));
    }

    public function test_a_free_shop_takes_no_sale_past_500_a_month(): void
    {
        [$owner] = self::owner(self::$free);
        self::fill_sales(self::$free, 500);
        $before = self::tally(self::$free, 'SELECT COUNT(*) FROM sales');
        [$status, $headers, $body] = self::sell(self::$free);
        $this->assertSame(200, $status, 'the register again, not the receipt');
        $this->assertArrayNotHasKey('hx-redirect', $headers);
        $this->assertStringContainsString('Free plan: up to 500 sales a month.', html_entity_decode(strip_tags($body), ENT_QUOTES));
        $this->assertSame($before, self::tally(self::$free, 'SELECT COUNT(*) FROM sales'), 'nothing saved');
        [, , $home] = self::request($owner, 'GET', 'home');
        $this->assertMatchesRegularExpression('/Sales this month 500 of 500/', strip_tags($home));
    }

    public function test_a_free_shop_pairs_no_device(): void
    {
        $code = self::cli(['pair-code', self::$free])['code'];
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        [$status, $r] = self::pair($key, $code, self::$free);
        $this->assertSame(402, $status, json_encode($r));
        $this->assertSame(false, $r['ok'] ?? null);
        $this->assertSame('plan_free', $r['error'] ?? null);
        $this->assertSame('The free plan has no apps. Talk to Radiance to move to the full plan.', $r['message'] ?? null);
        $this->assertSame(0, self::tally(self::$free, 'SELECT COUNT(*) FROM rpos_devices'), 'no device made');
    }
}

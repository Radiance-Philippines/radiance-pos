<?php
use PHPUnit\Framework\TestCase;

/*
 * Features per shop (#326; owner, 2026-11-12: "sa admin sana na aallow lang ang mga feature per shop", dialog "Features
 * per shop"; core/Features) through the real app: two throwaway shops served by `php -S` with dev/router.php, the admin's
 * file written where the admin writes it (the radiance-pos home's run/features/<slug>.json, dev/ here).
 * - each feature off: its pages answer 403 "not in this shop" (the layout's page; a toast to HTMX), its menu entries,
 *   tiles, buttons and fields are gone, its grants are not on Employees > Permissions, its Settings tab is not there,
 *   the sync pull lists it, and its device routes and pushes answer 403 feature_off; on again, all of it is back;
 * - the other shop is unaffected; a bad file is every feature on; the core's ids are ignored;
 * - nothing is deleted or changed: the shop's own switches stay as they were and come back when it's on again, a
 *   Settings save and an employee's save keep what is hidden;
 * - a job given while a feature is off gives its grants of it too, hidden until it's back, then used at once (#342;
 *   owner, 2026-11-12: "Ibigay pa rin, nakatago"): a Cashier added on the web with Gift cards off, another job given by
 *   Radiance support, a Manager added from a device with Expenses off.
 */
require_once __DIR__ . '/../tools/new-shop.php';
require_once __DIR__ . '/fixtures/support_pass.php';

final class FeaturesHttpTest extends TestCase
{
    private static ?array $server = null;
    private static string $slug = '';
    private static string $other = '';
    private static int $port = 0;
    private static string $repo = '';
    private static string $secret = '';
    /** @var array<string, array{0: string, 1: string}> cookie jar and CSRF token by who:slug */
    private static array $jars = [];

    public static function setUpBeforeClass(): void
    {
        if (!function_exists('proc_open') || !function_exists('curl_init')) {
            return;
        }
        self::$repo = dirname(__DIR__);
        $tag = bin2hex(random_bytes(3));
        self::$slug = 'rpos-features-test-' . $tag;
        self::$other = 'rpos-features-other-' . $tag;
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::$port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        foreach ([self::$slug, self::$other] as $slug) {
            self::cli(['make-shop', $slug, (string) self::$port]);
            // the shop's own switches on (Settings > Time clock, E-wallets, Invoice), a gift card, and Carla with Gift cards
            $pdo = self::pdo($slug);
            foreach ([\Radiance\TimeClock::SWITCH => '1', \Radiance\Wallets::SWITCH => '1', 'invoice_enable' => '1', 'work_order_enable' => '1', 'rpos_chat_retention_months' => '6'] as $key => $value) {
                $pdo->prepare('INSERT INTO app_config (key, value) VALUES (?, ?) ON CONFLICT (key) DO UPDATE SET value = excluded.value')->execute([$key, $value]);
            }
            $pdo->exec("INSERT INTO giftcards (giftcard_number, value, deleted) VALUES ('GC-0001', 50000, 0)");
            $pdo->exec("INSERT INTO grants (permission_id, person_id, menu_group) VALUES ('giftcards', 3, 'home')");
        }
        self::$secret = rpos_test_support_key(self::dir(self::$slug));
        @mkdir(self::$repo . '/dev/run/features', 0775, true);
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
        foreach ([self::$slug, self::$other] as $slug) {
            if ($slug === '') {
                continue;
            }
            @unlink(\Radiance\Features::file(self::$repo . '/dev', $slug));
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
        foreach (glob(sys_get_temp_dir() . '/rpos-features-jar-*') ?: [] as $jar) {
            @unlink($jar);
        }
    }

    protected function setUp(): void
    {
        if (self::$server === null) {
            $this->markTestSkipped('needs proc_open and curl');
        }
        self::off([]);
    }

    protected function tearDown(): void
    {
        if (self::$server !== null) {
            @unlink(\Radiance\Features::file(self::$repo . '/dev', self::$slug));
        }
    }

    private static function dir(string $slug): string
    {
        return self::$repo . '/dev/tenants/' . $slug;
    }

    /** The admin's file for the test shop, written as the admin writes it (a .tmp, then rename); null: no file */
    private static function off(?array $off, ?string $raw = null): void
    {
        $file = \Radiance\Features::file(self::$repo . '/dev', self::$slug);
        if ($off === null && $raw === null) {
            @unlink($file);

            return;
        }
        $tmp = dirname($file) . '/.' . self::$slug . '.json.tmp';
        file_put_contents($tmp, $raw ?? json_encode(['v' => 1, 'off' => $off, 'by' => 'staff@radianceph.com', 'at' => time()]));
        chmod($tmp, 0644);
        rename($tmp, $file);
    }

    /** dev/sync-e2e.php, its JSON answer */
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
        return new PDO('sqlite:' . self::dir($slug) . '/pos.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    }

    private static function setting(string $key, ?string $slug = null): ?string
    {
        $q = self::pdo($slug ?? self::$slug)->prepare('SELECT value FROM app_config WHERE key = ?');
        $q->execute([$key]);
        $value = $q->fetchColumn();

        return $value === false ? null : (string) $value;
    }

    // ---- the web

    /** @return array{0: int, 1: array<string, string>, 2: string} */
    private static function request(string $jar, string $method, string $path, array $post = [], bool $htmx = false, ?string $slug = null): array
    {
        $ch = curl_init('http://127.0.0.1:' . self::$port . '/' . ($slug ?? self::$slug) . '/' . $path);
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

    /** The owner (manager) signed in on a shop, once: [cookie jar, CSRF token] */
    private static function owner(?string $slug = null): array
    {
        $slug ??= self::$slug;

        return self::$jars['owner:' . $slug] ??= self::sign_in('manager', 'manager-password', $slug);
    }

    /** Someone signed in on a shop: [cookie jar, CSRF token] */
    private static function sign_in(string $username, string $password, ?string $slug = null): array
    {
        $slug ??= self::$slug;
        $jar = sys_get_temp_dir() . '/rpos-features-jar-' . bin2hex(random_bytes(4));
        [, , $page] = self::request($jar, 'GET', 'login', [], false, $slug);
        preg_match('/name="csrf_token" value="([0-9a-f]+)"/', $page, $m);
        [$status] = self::request($jar, 'POST', 'login/submit', ['username' => $username, 'password' => $password, 'csrf_token' => $m[1] ?? ''], false, $slug);
        TestCase::assertSame(302, $status, $username . ' signed in on ' . $slug);
        [, , $page] = self::request($jar, 'GET', 'home', [], false, $slug);
        preg_match('/<meta name="csrf-token" content="([0-9a-f]+)"/', $page, $m);

        return [$jar, $m[1] ?? ''];
    }

    /** Radiance support (the system user, who alone changes an employee's modules): [cookie jar, CSRF token] */
    private static function support(): array
    {
        if (isset(self::$jars['support'])) {
            return self::$jars['support'];
        }
        $jar = sys_get_temp_dir() . '/rpos-features-jar-' . bin2hex(random_bytes(4));
        [$status] = self::request($jar, 'GET', rpos_test_support_path(self::$secret, self::$slug));
        TestCase::assertSame(302, $status, 'Radiance support signed in');
        [, , $page] = self::request($jar, 'GET', 'home');
        preg_match('/<meta name="csrf-token" content="([0-9a-f]+)"/', $page, $m);

        return self::$jars['support'] = [$jar, $m[1] ?? ''];
    }

    /** @return array{message?: string, type?: string} */
    private static function toast(array $headers): array
    {
        return (array) (json_decode($headers['hx-trigger'] ?? '{}', true)['rpos-toast'] ?? []);
    }

    /**
     * What each feature hides, as the shop's owner sees it: its pages (403 "not in this shop" while it's off), the
     * pieces of other pages that go with it ([page, what it draws]), its permissions on Employees > Permissions (a new
     * employee's form), its Settings tab
     * @return array<string, array{pages: list<string>, gone: list<array{0: string, 1: string}>, perms: list<string>, tab: ?string}>
     */
    private static function features(): array
    {
        $link = static fn (string $module): string => '/' . self::$slug . '/' . $module . '"';

        return [
            'time_clock' => ['pages' => ['timesheet'], 'gone' => [['office', $link('timesheet')], ['config', 'config/tab/clock"']], 'perms' => [], 'tab' => 'clock'],
            'ewallets' => ['pages' => ['cashups/ewallet'], 'gone' => [['config', 'config/tab/ewallets"']], 'perms' => [\Radiance\Wallets::PERMISSION], 'tab' => 'ewallets'],
            'giftcards' => ['pages' => ['giftcards'], 'gone' => [['home', $link('giftcards')], ['sales', 'value="Gift Card"'], ['config/tab/general', 'name="giftcard_number"']], 'perms' => ['giftcards'], 'tab' => null],
            'item_kits' => ['pages' => ['item_kits'], 'gone' => [['home', $link('item_kits')]], 'perms' => ['item_kits'], 'tab' => null],
            'invoices' => ['pages' => [], 'gone' => [['config', 'config/tab/invoice"'], ['sales', 'value="sale_invoice"'], ['sales', 'value="sale_quote"']], 'perms' => [], 'tab' => 'invoice'],
            'chat' => ['pages' => ['chat'], 'gone' => [['home', 'rpos-chat-link'], ['items', 'chat/share?ref=item:1'], ['config/tab/general', 'name="rpos_chat_retention_months"']], 'perms' => [], 'tab' => null],
            'notices' => ['pages' => ['notices', 'home/notice'], 'gone' => [['home', 'rpos-notice-link'], ['office', $link('notices')], ['config/tab/general', 'name="rpos_notice_update_months"']], 'perms' => ['notices'], 'tab' => null],
            'expenses' => ['pages' => ['expenses', 'expenses_categories'], 'gone' => [['home', $link('expenses')], ['office', $link('expenses_categories')]], 'perms' => ['expenses', 'expenses_categories', 'reports_expenses_categories'], 'tab' => null],
            'supplier_orders' => ['pages' => ['orders', 'orders/low_stock'], 'gone' => [['receivings', 'id="rpos-orders-list"'], ['receivings', 'value="order"'], ['config/tab/general', 'name="rpos_order_lead_days"']], 'perms' => [], 'tab' => null],
            'refer' => ['pages' => ['refer'], 'gone' => [['home/profile', 'rpos-profile-refer-go']], 'perms' => [], 'tab' => null],
        ];
    }

    public function test_each_feature_off_is_gone_from_the_web_and_back_when_on(): void
    {
        $this->assertSame(\Radiance\Features::MAY_BE_OFF, array_keys(self::features()), 'every feature that may be off');
        [$owner, $csrf] = self::owner();
        $page = static fn (string $path): string => self::request($owner, 'GET', $path)[2];
        // an item in the register's cart, so it draws its payment types
        [$status] = self::request($owner, 'POST', 'sales/add', ['csrf_token' => $csrf, 'item' => '1'], true);
        $this->assertSame(200, $status, 'an item in the cart');
        foreach (self::features() as $id => $f) {
            // on (no file): everything there
            self::off(null);
            foreach ($f['pages'] as $path) {
                [$status, , $body] = self::request($owner, 'GET', $path);
                $this->assertStringNotContainsString('data-rpos-feature-off', $body, $id . ' on: ' . $path);
                $this->assertNotSame(403, $status, $id . ' on: ' . $path);
            }
            foreach ($f['gone'] as [$path, $needle]) {
                $this->assertStringContainsString($needle, $page($path), $id . ' on: ' . $path . ' draws ' . $needle);
            }
            $form = $page('employees/view');
            foreach ($f['perms'] as $perm) {
                $this->assertStringContainsString('data-rpos-perm="' . $perm . '"', $form, $id . ' on: ' . $perm);
            }

            // off: gone
            self::off([$id]);
            foreach ($f['pages'] as $path) {
                [$status, , $body] = self::request($owner, 'GET', $path);
                $this->assertSame(403, $status, $id . ' off: ' . $path);
                $this->assertStringContainsString('data-rpos-feature-off="' . $id . '"', $body, $id . ' off: ' . $path . ' says so in the layout');
                $this->assertStringContainsString('Not in this shop', $body, $path);
                $this->assertStringContainsString('radiance-nav-inner', $body, $path . ': with the shop\'s menu');
                // an HTMX request: the words as a toast, the page left as it is
                [$status, $headers, $json] = self::request($owner, 'GET', $path, [], true);
                $this->assertSame(403, $status, $id . ' off, HTMX: ' . $path);
                $this->assertSame('warning', self::toast($headers)['type'] ?? null, $path);
                $this->assertStringContainsString(': not in this shop\'s POS v3.', self::toast($headers)['message'] ?? '', $path);
                $this->assertSame('none', $headers['hx-reswap'] ?? null, $path);
                $this->assertSame(['success' => false, 'error' => 'feature_off', 'feature' => $id], array_intersect_key((array) json_decode($json, true), ['success' => 1, 'error' => 1, 'feature' => 1]), $path);
            }
            foreach ($f['gone'] as [$path, $needle]) {
                $this->assertStringNotContainsString($needle, $page($path), $id . ' off: ' . $path . ' without ' . $needle);
            }
            $form = $page('employees/view');
            foreach ($f['perms'] as $perm) {
                $this->assertStringNotContainsString('data-rpos-perm="' . $perm . '"', $form, $id . ' off: ' . $perm . ' not on the Permissions tab');
            }
            if ($f['tab'] !== null) {
                [$status, , $body] = self::request($owner, 'GET', 'config/tab/' . $f['tab']);
                $this->assertSame(200, $status, $f['tab']);
                $this->assertStringContainsString('id="info_tab"', $body, $id . ' off: config/tab/' . $f['tab'] . ' is the Information tab, as a tab that isn\'t');
            }
            // the rest of the shop works as before
            foreach (['home', 'sales', 'items', 'config', 'office'] as $path) {
                $this->assertSame(200, self::request($owner, 'GET', $path)[0], $id . ' off: ' . $path);
            }
        }
        self::off(null);

        // a Settings switch's write while it's off: refused, the shop's value as it was
        self::off(['time_clock', 'ewallets', 'invoices']);
        foreach (['config/save_clock' => [\Radiance\TimeClock::SWITCH => '0'], 'config/save_ewallets' => [\Radiance\Wallets::SWITCH => '0'], 'config/save_invoice' => ['invoice_enable' => '0']] as $path => $post) {
            [$status, $headers] = self::request($owner, 'POST', $path, ['csrf_token' => $csrf] + $post, true);
            $this->assertSame(403, $status, $path);
            $this->assertStringContainsString('not in this shop', self::toast($headers)['message'] ?? '', $path);
        }
        // the co-worker's card stays without the chat (it's on every name), without its Message button
        self::off(['chat']);
        [$status, , $card] = self::request($owner, 'GET', 'chat/person/3', [], true);
        $this->assertSame(200, $status, 'chat/person');
        $this->assertStringNotContainsString('rpos-person-message', $card);
        self::off(null);
        $this->assertStringContainsString('rpos-person-message', self::request($owner, 'GET', 'chat/person/3', [], true)[2]);
    }

    public function test_nothing_is_deleted_and_the_shops_own_switches_come_back_when_it_is_on_again(): void
    {
        [$owner, $csrf] = self::owner();
        $counts = static fn (): array => array_map(static fn (string $t): int => (int) self::pdo(self::$slug)->query('SELECT COUNT(*) FROM ' . $t)->fetchColumn(),
            ['giftcards' => 'giftcards', 'grants' => 'grants', 'app_config' => 'app_config', 'expense_categories' => 'expense_categories', 'item_kits' => 'item_kits']);
        $before = $counts();
        self::off(\Radiance\Features::MAY_BE_OFF);

        // every Settings page as the owner sees it: none of the three tabs, and a General save keeps the hidden fields
        [, , $settings] = self::request($owner, 'GET', 'config');
        foreach (['clock', 'ewallets', 'invoice'] as $tab) {
            $this->assertStringNotContainsString('config/tab/' . $tab . '"', $settings, $tab);
        }
        // the hidden fields posted all the same (an old page, a device): never read
        $kept = ['rpos_notice_update_months' => self::setting('rpos_notice_update_months'), 'rpos_order_lead_days' => self::setting('rpos_order_lead_days'), 'giftcard_number' => self::setting('giftcard_number')];
        [$status, $headers, $out] = self::request($owner, 'POST', 'config/save_general', ['csrf_token' => $csrf, 'lines_per_page' => '25', 'rpos_chat_retention_months' => '2',
            'rpos_notice_update_months' => '5', 'rpos_order_lead_days' => '3', 'giftcard_number' => 'random'], true);
        $this->assertSame(200, $status, json_encode(self::toast($headers)) . $out);
        $this->assertContains(self::toast($headers)['type'] ?? '', ['success', 'warning'], (self::toast($headers)['message'] ?? '') . $out);
        $this->assertSame('25', self::setting('lines_per_page'), 'the rest of the tab saved');
        $this->assertSame('6', self::setting('rpos_chat_retention_months'), 'the chat\'s retention as it was');
        foreach ($kept as $key => $value) {
            $this->assertSame($value, self::setting($key), $key . ' as it was');
        }

        // an employee saved by Radiance support with what the tab shows: Carla's Gift cards kept
        [$support, $support_csrf] = self::support();
        [$status, , $out] = self::request($support, 'POST', 'employees/save/3', ['csrf_token' => $support_csrf, 'first_name' => 'Carla', 'last_name' => 'Cruz', 'username' => 'carla', 'language' => ':',
            'branches_mode' => 'all', 'branches' => ['1'], 'grants' => ['sales', 'items']]);
        $this->assertSame(200, $status, $out);
        $held = self::pdo(self::$slug)->query('SELECT permission_id FROM grants WHERE person_id = 3 ORDER BY permission_id')->fetchAll(PDO::FETCH_COLUMN);
        $this->assertContains('giftcards', $held, 'kept while hidden');
        $this->assertContains('sales', $held);

        $this->assertSame($before, $counts(), 'nothing deleted');
        foreach ([\Radiance\TimeClock::SWITCH, \Radiance\Wallets::SWITCH, 'invoice_enable', 'work_order_enable'] as $key) {
            $this->assertSame('1', self::setting($key), $key . ': the shop\'s own switch, never rewritten');
        }

        // on again: the shop's last choice
        self::off(null);
        [, , $clock] = self::request($owner, 'GET', 'config/tab/clock');
        $this->assertMatchesRegularExpression('/id="' . \Radiance\TimeClock::SWITCH . '"[^>]*checked/', $clock, 'the Time clock switch on, as the shop left it');
        [, , $wallets] = self::request($owner, 'GET', 'config/tab/ewallets');
        $this->assertMatchesRegularExpression('/id="' . \Radiance\Wallets::SWITCH . '"[^>]*checked/', $wallets);
        $this->assertStringContainsString('value="sale_invoice"', self::request($owner, 'GET', 'sales')[2], 'the register\'s invoices back');
        $this->assertMatchesRegularExpression('/name="rpos_chat_retention_months"[^>]*value="6"/', self::request($owner, 'GET', 'config/tab/general')[2]);
        [, , $form] = self::request($support, 'GET', 'employees/view/3');
        $this->assertMatchesRegularExpression('/data-rpos-perm="giftcards"[^>]*checked/', $form, 'Carla\'s Gift cards on her tab again');
    }

    // ---- a job given while its feature is off (#342; owner, 2026-11-12, on #326: "Ibigay pa rin, nakatago")

    /** @return list<string> the person's grants in the shop's file */
    private static function held(int $person_id): array
    {
        return self::pdo(self::$slug)->query('SELECT permission_id FROM grants WHERE person_id = ' . $person_id . ' ORDER BY permission_id')->fetchAll(PDO::FETCH_COLUMN);
    }

    private static function person(string $username): int
    {
        return (int) self::pdo(self::$slug)->query("SELECT person_id FROM employees WHERE username = '$username'")->fetchColumn();
    }

    /** @return array<string, list<string>> each job's boxes as the employee form ticks them (data-rpos-role-ids) */
    private static function jobs(string $form): array
    {
        preg_match_all('/name="perm_role" value="([a-z]+)"[^>]*data-rpos-role-ids=\'([^\']*)\'/', $form, $m, PREG_SET_ORDER);
        $jobs = [];
        foreach ($m as [, $job, $ids]) {
            $jobs[$job] = (array) json_decode(html_entity_decode($ids, ENT_QUOTES | ENT_HTML5), true);
        }

        return $jobs;
    }

    /** A sorted list, to compare grants */
    private static function sorted(array $ids): array
    {
        sort($ids);

        return array_values(array_unique($ids));
    }

    public function test_a_cashier_added_while_gift_cards_are_off_holds_it_hidden_and_uses_it_when_they_are_back(): void
    {
        [$owner, $csrf] = self::owner();
        [$support, $support_csrf] = self::support();
        $person = static fn (string $first, string $username): array => ['first_name' => $first, 'last_name' => 'Reyes', 'username' => $username, 'password' => $username . '-password-1',
            'repeat_password' => $username . '-password-1', 'language' => ':', 'branches_mode' => 'all', 'branches' => ['1']];

        // Gift cards on: the Cashier job's boxes, Gil added by Radiance support as a Cashier without Gift cards (Other)
        $with = self::jobs(self::request($owner, 'GET', 'employees/view')[2])['cashier'] ?? [];
        $this->assertContains('giftcards', $with);
        self::request($support, 'POST', 'employees/save', ['csrf_token' => $support_csrf, 'grants' => array_values(array_diff($with, ['giftcards']))] + $person('Gil', 'gilreyes'));
        $gil = self::person('gilreyes');
        $this->assertGreaterThan(0, $gil);
        $this->assertNotContains('giftcards', self::held($gil));

        // Gift cards off: the Cashier's boxes are without it; the owner adds Dana as a Cashier with them
        self::off(['giftcards']);
        $cashier = self::jobs(self::request($owner, 'GET', 'employees/view')[2])['cashier'] ?? [];
        $this->assertSame(array_values(array_diff($with, ['giftcards'])), $cashier, 'the job\'s boxes without Gift cards');
        [$status, , $out] = self::request($owner, 'POST', 'employees/save', ['csrf_token' => $csrf, 'perm_role' => 'cashier', 'grants' => $cashier] + $person('Dana', 'danareyes'));
        $this->assertSame(200, $status, $out);
        $dana = self::person('danareyes');
        $this->assertGreaterThan(0, $dana, $out);
        $expected = self::sorted(array_merge($with, ['home', 'sales_stock']));
        $this->assertSame($expected, self::held($dana), 'the whole Cashier job: Gift cards in the database too');
        $log = self::pdo(self::$slug)->query("SELECT summary FROM rpos_activity WHERE action = 'employee.saved' AND what_id = '$dana' ORDER BY activity_id DESC")->fetchColumn();
        $this->assertStringContainsString('+giftcards', (string) $log, 'the activity log says she got it');

        // hidden: not on her Permissions tab, where she is a Cashier; Gift cards is "not in this shop" for her
        [, , $form] = self::request($owner, 'GET', 'employees/view/' . $dana);
        $this->assertStringNotContainsString('data-rpos-perm="giftcards"', $form);
        $this->assertMatchesRegularExpression('/name="perm_role" value="cashier" checked/', $form);
        [$jar] = self::sign_in('danareyes', 'danareyes-password-1');
        [$status, , $body] = self::request($jar, 'GET', 'giftcards');
        $this->assertSame(403, $status);
        $this->assertStringContainsString('data-rpos-feature-off="giftcards"', $body);

        // a save of her keeps it: the owner's (her grants as they are) and Radiance support's (the tab as it shows)
        self::request($owner, 'POST', 'employees/save/' . $dana, ['csrf_token' => $csrf, 'first_name' => 'Dana', 'last_name' => 'Reyes', 'phone_number' => '0917 555 0142', 'username' => 'danareyes', 'language' => ':']);
        $this->assertSame('0917 555 0142', (string) self::pdo(self::$slug)->query('SELECT phone_number FROM people WHERE person_id = ' . $dana)->fetchColumn(), 'the owner\'s save went through');
        $this->assertSame($expected, self::held($dana));
        [$status, , $out] = self::request($support, 'POST', 'employees/save/' . $dana, ['csrf_token' => $support_csrf, 'first_name' => 'Dana', 'last_name' => 'Reyes', 'username' => 'danareyes', 'language' => ':',
            'branches_mode' => 'all', 'branches' => ['1'], 'grants' => $cashier]);
        $this->assertSame(200, $status, $out);
        $this->assertSame($expected, self::held($dana), 'kept while hidden');

        // a job given later, by Radiance support: Fe (Other) made a Cashier has it too; Gil, a Cashier on the tab already, is unchanged
        self::request($support, 'POST', 'employees/save', ['csrf_token' => $support_csrf, 'grants' => ['customers']] + $person('Fe', 'fereyes'));
        $fe = self::person('fereyes');
        $this->assertSame(['customers', 'home'], self::held($fe));
        [, , $out] = self::request($support, 'POST', 'employees/save/' . $fe, ['csrf_token' => $support_csrf, 'grants' => $cashier, 'password' => '', 'repeat_password' => ''] + $person('Fe', 'fereyes'));
        $this->assertSame($expected, self::held($fe), 'Fe given the Cashier job: Gift cards too');
        $gil_before = self::held($gil);
        self::request($support, 'POST', 'employees/save/' . $gil, ['csrf_token' => $support_csrf, 'grants' => $cashier, 'password' => '', 'repeat_password' => ''] + $person('Gil', 'gilreyes'));
        $this->assertSame($gil_before, self::held($gil), 'Gil\'s job did not change: no grant added or taken');
        $this->assertNotContains('giftcards', self::held($gil));

        // Gift cards on again: on her tab, ticked, still a Cashier, and she opens Gift cards at once
        self::off(null);
        [, , $form] = self::request($owner, 'GET', 'employees/view/' . $dana);
        $this->assertMatchesRegularExpression('/data-rpos-perm="giftcards"[^>]*checked/', $form);
        $this->assertMatchesRegularExpression('/name="perm_role" value="cashier" checked/', $form);
        [$status, , $body] = self::request($jar, 'GET', 'giftcards');
        $this->assertSame(200, $status, 'Dana opens Gift cards');
        $this->assertStringNotContainsString('data-rpos-feature-off', $body);
        $this->assertMatchesRegularExpression('/name="perm_role" value="cashier" checked/', self::request($owner, 'GET', 'employees/view/' . $fe)[2]);
    }

    public function test_the_other_shop_a_bad_file_and_the_cores_ids_change_nothing(): void
    {
        [$owner] = self::owner();
        [$other] = self::owner(self::$other);
        self::off(\Radiance\Features::MAY_BE_OFF);
        foreach (['giftcards', 'item_kits', 'expenses', 'notices', 'orders', 'refer', 'timesheet', 'chat'] as $path) {
            $this->assertSame(403, self::request($owner, 'GET', $path)[0], 'this shop: ' . $path);
            [$status, , $body] = self::request($other, 'GET', $path, [], false, self::$other);
            $this->assertNotSame(403, $status, 'the other shop: ' . $path);
            $this->assertStringNotContainsString('data-rpos-feature-off', $body, 'the other shop: ' . $path);
        }
        $this->assertStringContainsString('config/tab/clock"', self::request($other, 'GET', 'config', [], false, self::$other)[2], 'the other shop\'s Time clock tab');

        // a file that doesn't parse, or isn't one: every feature on
        foreach (['{"v": 1, "off": ["giftcards"', '', 'null', '{"off": ["giftcards"]}', '{"v": 1, "off": "giftcards"}'] as $raw) {
            self::off(null, $raw);
            [$status, , $body] = self::request($owner, 'GET', 'giftcards');
            $this->assertSame(200, $status, 'bad file ' . $raw);
            $this->assertStringNotContainsString('data-rpos-feature-off', $body);
        }
        // the core's ids, and an unknown one: ignored
        self::off(\Radiance\Features::ALWAYS_ON + [99 => 'nonsense']);
        foreach (['home', 'sales', 'items', 'cashups', 'reports', 'employees', 'config', 'giftcards'] as $path) {
            [$status, , $body] = self::request($owner, 'GET', $path);
            $this->assertSame(200, $status, $path);
            $this->assertStringNotContainsString('data-rpos-feature-off', $body, $path);
        }
    }

    // ---- a paired device

    /** A request signed as the device signs it: [status, JSON answer or raw body] */
    private static function signed(\OpenSSLAsymmetricKey $key, int $device_id, string $method, string $path, ?array $json = null, string $person = '', ?string $slug = null): array
    {
        $body = $json === null ? '' : json_encode($json, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $uri = '/' . ($slug ?? self::$slug) . '/' . $path;
        // never the same signed request twice for the same second (core/Sync/Devices: a replay)
        static $signed = [];
        $request = strtoupper($method) . ' ' . $uri . ' ' . hash('sha256', $body) . ' ' . $person . ' ' . $device_id;
        $time = min(time(), ($signed[$request] ?? PHP_INT_MAX) - 1);
        $signed[$request] = $time;
        openssl_sign(strtoupper($method) . "\n" . $uri . "\n" . $time . "\n" . hash('sha256', $body) . "\n" . $person, $sig, $key, OPENSSL_ALGO_SHA256);
        $headers = ['Content-Type: application/json', 'X-Rpos-Device: ' . $device_id, 'X-Rpos-Time: ' . $time, 'X-Rpos-Sig: ' . base64_encode($sig)];
        if ($person !== '') {
            $headers[] = 'X-Rpos-Person: ' . $person;
        }
        $ch = curl_init('http://127.0.0.1:' . self::$port . $uri);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_HTTPHEADER => $headers, CURLOPT_CUSTOMREQUEST => $method]
            + ($method === 'POST' ? [CURLOPT_POSTFIELDS => $body] : []));
        $out = (string) curl_exec($ch);
        $decoded = json_decode($out, true);

        return [(int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), is_array($decoded) ? $decoded : $out];
    }

    /** A device paired anew with a shop, its owner signed in on it: [key, device id, the owner's header] */
    private function paired(string $name, ?string $slug = null): array
    {
        $slug ??= self::$slug;
        $code = self::cli(['pair-code', $slug])['code'];
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $public = preg_replace('/-----[^-]+-----|\s/', '', openssl_pkey_get_details($key)['key']);
        [$status, $r] = self::signed($key, 0, 'POST', 'sync/pair', ['code' => $code, 'public_key' => $public, 'key_store' => 'tpm', 'name' => $name, 'platform' => 'android', 'app_version' => '0.1.0', 'schema' => 41], '', $slug);
        $this->assertSame(200, $status, json_encode($r));
        $device = (int) $r['device_id'];
        [$status, $r] = self::signed($key, $device, 'POST', 'sync/signin', ['username' => 'manager', 'password' => 'manager-password'], '', $slug);
        $this->assertSame(200, $status, json_encode($r));

        return [$key, $device, $r['person_id'] . '.' . $r['person_token']];
    }

    public function test_a_paired_device_hears_what_is_off_and_is_refused_it(): void
    {
        [$key, $device, $owner] = $this->paired('FEATURES');
        $pull = fn (): array => self::signed($key, $device, 'GET', 'sync/pull?after=0&limit=1', null, $owner);

        // all on: the pull's added field is an empty list, the shop's tabs all editable
        [$status, $r] = $pull();
        $this->assertSame(200, $status, json_encode($r));
        $this->assertSame(['off' => []], $r['features'] ?? null);
        $this->assertSame(\Radiance\SettingsTabs::SHOP, $r['settings']['editable']);
        $this->assertArrayHasKey('ops', $r);

        // a push of a gift card with gift cards on is not refused for the feature (its bad chain is its own refusal)
        $entry = ['seq' => 1, 'hlc' => 1, 'tbl' => 'giftcards', 'op' => 'I', 'pk' => '{"giftcard_id":10000000001}', 'data' => '{}', 'cols' => '', 'delta' => '', 'hash' => str_repeat('0', 64), 'person' => 2];
        $push = fn (array $e): array => self::signed($key, $device, 'POST', 'sync/push', ['schema' => 41, 'core' => '0.1.0', 'people' => [(string) explode('.', $owner)[0] => explode('.', $owner)[1]], 'ops' => [$e]]);
        [$status, $r] = $push($entry);
        $this->assertNotSame('feature_off', $r['error'] ?? null, json_encode($r));

        foreach (\Radiance\Features::MAY_BE_OFF as $id) {
            self::off([$id]);
            [$status, $r] = $pull();
            $this->assertSame(200, $status, $id);
            $this->assertSame(['off' => [$id]], $r['features'], $id . ': the pull lists it');
            $tab = array_search($id, \Radiance\Features::TABS, true);
            $this->assertSame(array_values(array_diff(\Radiance\SettingsTabs::SHOP, $tab === false ? [] : [$tab])), $r['settings']['editable'], $id . ': settings.editable');
        }

        // its device routes: 403 feature_off in the shop's language, with the feature
        $refused = function (array $answer, string $id, string $what): void {
            [$status, $r] = $answer;
            $this->assertSame(403, $status, $what . ': ' . json_encode($r));
            $this->assertSame(false, $r['ok'] ?? null, $what);
            $this->assertSame('feature_off', $r['error'] ?? null, $what);
            $this->assertSame($id, $r['feature'] ?? null, $what);
            $this->assertSame(\Radiance\Features::name($id) . ': not in this shop\'s POS v3. If the shop needs it, ask the owner to tell Radiance.', $r['message'] ?? null, $what);
        };
        \Radiance\Lang::use('en-US');
        self::off(['time_clock']);
        $refused(self::signed($key, $device, 'GET', 'sync/office/timesheet', null, $owner), 'time_clock', 'sync/office/timesheet');
        $refused(self::signed($key, $device, 'POST', 'sync/office/punches/add', ['person_id' => 2], $owner), 'time_clock', 'sync/office/punches/add');
        $refused(self::signed($key, $device, 'POST', 'sync/office/settings', ['tab' => 'clock', 'fields' => [\Radiance\TimeClock::SWITCH => false]], $owner), 'time_clock', 'the Time clock tab');
        self::off(['refer']);
        $refused(self::signed($key, $device, 'GET', 'sync/office/refer', null, $owner), 'refer', 'sync/office/refer');
        self::off(['ewallets']);
        $refused(self::signed($key, $device, 'POST', 'sync/office/settings', ['tab' => 'ewallets', 'fields' => [\Radiance\Wallets::SWITCH => false]], $owner), 'ewallets', 'the E-wallets tab');
        self::off(['invoices']);
        $refused(self::signed($key, $device, 'POST', 'sync/office/settings', ['tab' => 'invoice', 'fields' => ['invoice_enable' => false]], $owner), 'invoices', 'the Invoice tab');
        foreach (['time_clock', 'ewallets', 'invoices'] as $id) {
            $this->assertSame('1', self::setting($id === 'time_clock' ? \Radiance\TimeClock::SWITCH : ($id === 'ewallets' ? \Radiance\Wallets::SWITCH : 'invoice_enable')), $id . ': never saved');
        }
        // a push that changes a feature's table: refused with its entry, nothing applied
        foreach (['giftcards' => 'giftcards', 'expenses' => 'expenses', 'item_kits' => 'rpos_kits', 'supplier_orders' => 'rpos_orders', 'ewallets' => 'rpos_wallet_entries'] as $id => $table) {
            self::off([$id]);
            [$status, $r] = $push(['tbl' => $table] + $entry);
            $refused([$status, $r], $id, 'a push to ' . $table);
            $this->assertSame(1, $r['seq'] ?? null, $table);
        }
        $this->assertSame('0', (string) self::pdo(self::$slug)->query('SELECT applied_seq FROM rpos_devices WHERE device_id = ' . $device)->fetchColumn(), 'nothing applied');
        // the rest of the device's work goes on: the timesheet with the time clock on, Refer & earn, a shop's tab
        self::off(['giftcards']);
        $this->assertSame(200, self::signed($key, $device, 'GET', 'sync/office/timesheet', null, $owner)[0]);
        $this->assertSame(200, self::signed($key, $device, 'GET', 'sync/office/refer', null, $owner)[0]);
        [$status, $r] = self::signed($key, $device, 'POST', 'sync/office/settings', ['tab' => 'clock', 'fields' => [\Radiance\TimeClock::SWITCH => true]], $owner);
        $this->assertSame(200, $status, json_encode($r));

        // the other shop's device hears nothing off
        self::off(\Radiance\Features::MAY_BE_OFF);
        [$other_key, $other_device, $other_owner] = $this->paired('OTHER', self::$other);
        [$status, $r] = self::signed($other_key, $other_device, 'GET', 'sync/pull?after=0&limit=1', null, $other_owner, self::$other);
        $this->assertSame(200, $status);
        $this->assertSame(['off' => []], $r['features']);
        $this->assertSame(\Radiance\SettingsTabs::SHOP, $r['settings']['editable']);
        [, $r] = $pull();
        $this->assertSame(\Radiance\Features::MAY_BE_OFF, $r['features']['off'], 'this shop: every one, in the admin\'s order');
    }

    public function test_a_manager_added_from_a_device_while_expenses_are_off_holds_them_hidden_and_uses_them_when_they_are_back(): void
    {
        $expenses = ['expenses', 'expenses_categories', 'reports_expenses_categories'];
        [$key, $device, $by] = $this->paired('JOBS');
        // Expenses on: the Manager job's switches, as the device is told them
        [$status, $r] = self::signed($key, $device, 'GET', 'sync/office/employees', null, $by);
        $this->assertSame(200, $status, json_encode($r));
        $with = $r['jobs']['manager'];
        $this->assertSame($expenses, array_values(array_intersect($with, $expenses)));

        // Expenses off: the job is without them; Eli added as a Manager from the device has them all the same
        self::off(['expenses']);
        [, $r] = self::signed($key, $device, 'GET', 'sync/office/employees', null, $by);
        $this->assertSame(array_values(array_diff($with, $expenses)), $r['jobs']['manager']);
        [$status, $r] = self::signed($key, $device, 'POST', 'sync/office/employees', ['first_name' => 'Eli', 'last_name' => 'Tan', 'email' => '', 'phone_number' => '', 'username' => 'elitan',
            'password' => 'eli-password-1', 'repeat_password' => 'eli-password-1', 'language' => ':', 'job' => 'manager', 'branches' => ['1']], $by);
        $this->assertSame(200, $status, json_encode($r));
        $eli = (int) $r['employee']['person_id'];
        $held = self::held($eli);
        foreach ($expenses as $id) {
            $this->assertContains($id, $held, $id . ': the Manager job\'s, in the database');
        }
        $this->assertSame(self::sorted(array_merge($with, ['home', 'office', 'items_stock', 'receivings_stock', 'sales_stock'])), $held, 'the whole Manager job, nothing more');

        // hidden: off her Permissions tab, where she is a Manager; Expenses is "not in this shop" for her
        [$owner] = self::owner();
        [, , $form] = self::request($owner, 'GET', 'employees/view/' . $eli);
        foreach ($expenses as $id) {
            $this->assertStringNotContainsString('data-rpos-perm="' . $id . '"', $form, $id);
        }
        $this->assertMatchesRegularExpression('/name="perm_role" value="manager" checked/', $form);
        [$jar] = self::sign_in('elitan', 'eli-password-1');
        foreach (['expenses', 'expenses_categories'] as $path) {
            [$status, , $body] = self::request($jar, 'GET', $path);
            $this->assertSame(403, $status, $path);
            $this->assertStringContainsString('data-rpos-feature-off="expenses"', $body, $path);
        }
        // a change of her from the device (never her grants) keeps them
        [$status, $r] = self::signed($key, $device, 'POST', 'sync/office/employees/' . $eli, ['last_name' => 'Tan-Cruz'], $by);
        $this->assertSame(200, $status, json_encode($r));
        $this->assertSame($held, self::held($eli));

        // Expenses on again: ticked on her tab, still a Manager, and she opens Expenses and Expense types at once
        self::off(null);
        [, , $form] = self::request($owner, 'GET', 'employees/view/' . $eli);
        foreach ($expenses as $id) {
            $this->assertMatchesRegularExpression('/data-rpos-perm="' . $id . '"[^>]*checked/', $form, $id);
        }
        $this->assertMatchesRegularExpression('/name="perm_role" value="manager" checked/', $form);
        foreach (['expenses', 'expenses_categories'] as $path) {
            [$status, , $body] = self::request($jar, 'GET', $path);
            $this->assertSame(200, $status, $path);
            $this->assertStringNotContainsString('data-rpos-feature-off', $body, $path);
        }
    }
}

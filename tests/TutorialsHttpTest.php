<?php
use PHPUnit\Framework\TestCase;

/*
 * The tutorials through the web server (#103, modules/tutorials): each person sees the tutorials of their own screens
 * (a cashier the Kahera's and the chat, the shop's admin all of them), Sinag offers a page's under the top bar, the
 * footer links to them all, a video opens in the slide-over, and one of a screen the person does not have is not
 * served. Posting a notice and the Settings tabs that stay Radiance support's (Tutorials::SYSTEM_ONLY: BIR setup, Email)
 * are Radiance support's alone (#275); the shop's own Settings tabs' are the owner's again (#320). A new shop on the
 * built-in server (dev/router.php).
 */
require_once __DIR__ . '/../tools/new-shop.php';
require_once __DIR__ . '/fixtures/support_pass.php';

final class TutorialsHttpTest extends TestCase
{
    private static ?array $server = null;
    private static string $slug = '';
    private static string $dir = '';
    private static int $port = 0;
    private static string $secret = '';

    public static function setUpBeforeClass(): void
    {
        if (!function_exists('proc_open') || !function_exists('curl_init')) {
            return;
        }
        self::$slug = 'rpos-tutorials-test-' . bin2hex(random_bytes(3));
        self::$dir = dirname(__DIR__) . '/dev/tenants/' . self::$slug;
        mkdir(self::$dir, 0700, true);
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::$port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        file_put_contents(self::$dir . '/.env', 'BASE_URL=http://127.0.0.1:' . self::$port . '/' . self::$slug . "/\nENV=local\nDB_DRIVER=sqlite\n");
        rpos_new_shop_build(self::$dir . '/pos.sqlite', ['company' => 'Tutorials Test', 'address' => 'Lipa City', 'phone' => '0917 123 4567', 'email' => '', 'location' => '',
            'admin_username' => 'manager', 'admin_password_hash' => password_hash('manager-password', PASSWORD_BCRYPT, ['cost' => 4])], dirname(__DIR__));
        $db = new PDO('sqlite:' . self::$dir . '/pos.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $db->exec("UPDATE app_config SET value = 'en-US' WHERE key = 'language_code'");
        $db->exec("UPDATE app_config SET value = 'english' WHERE key = 'language'");
        // a cashier: Home and Sales only
        $db->exec("INSERT INTO people (first_name, last_name, phone_number, email, address_1, address_2, city, state, zip, country, comments) VALUES ('Carla', 'Cruz', '', '', '', '', '', '', '', '', '')");
        $cashier = (int) $db->lastInsertId();
        $db->prepare("INSERT INTO employees (username, password, person_id, hash_version, language, language_code) VALUES ('carla', ?, ?, 2, '', '')")->execute([password_hash('cashier-password', PASSWORD_BCRYPT, ['cost' => 4]), $cashier]);
        foreach ([['home', 'both'], ['sales', 'home']] as [$permission, $group]) {
            $db->prepare('INSERT INTO grants (permission_id, person_id, menu_group) VALUES (?, ?, ?)')->execute([$permission, $cashier, $group]);
        }
        $db = null;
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
        foreach ([self::$dir] as $dir) {
            if ($dir !== '' && is_dir($dir)) {
                $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
                foreach ($it as $f) {
                    $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
                }
                rmdir($dir);
            }
        }
        foreach (glob(sys_get_temp_dir() . '/rpos-tutorials-jar-*') ?: [] as $jar) {
            @unlink($jar);
        }
    }

    protected function setUp(): void
    {
        if (self::$server === null) {
            $this->markTestSkipped('needs proc_open and curl');
        }
    }

    /** @return array{0: int, 1: array<string, string>, 2: string} */
    private static function request(string $jar, string $method, string $path, string $post = '', array $headers = []): array
    {
        $ch = curl_init('http://127.0.0.1:' . self::$port . '/' . self::$slug . '/' . $path);
        $got = [];
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_COOKIEJAR => $jar,
            CURLOPT_COOKIEFILE => $jar,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_HTTPHEADER => $headers,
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
            curl_setopt($ch, CURLOPT_POSTFIELDS, $post);
        }
        $body = (string) curl_exec($ch);

        return [(int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), $got, $body];
    }

    /** Signed in: [cookie jar, the session's CSRF token] */
    private static function sign_in(string $username, string $password): array
    {
        $jar = sys_get_temp_dir() . '/rpos-tutorials-jar-' . bin2hex(random_bytes(4));
        [, , $page] = self::request($jar, 'GET', 'login');
        preg_match('/name="csrf_token" value="([0-9a-f]+)"/', $page, $m);
        [$status] = self::request($jar, 'POST', 'login/submit', http_build_query(['username' => $username, 'password' => $password, 'csrf_token' => $m[1] ?? '']));
        TestCase::assertSame(302, $status, 'signed in as ' . $username);
        [, , $page] = self::request($jar, 'GET', 'home');
        preg_match('/<meta name="csrf-token" content="([0-9a-f]+)"/', $page, $m);

        return [$jar, $m[1] ?? ''];
    }

    private static function ids(string $page): array
    {
        preg_match_all('/data-rpos-tutorial-card="([a-z-]+)"/', $page, $m);

        return $m[1];
    }

    public function test_the_admin_has_them_all_and_sinag_offers_each_page_its_own(): void
    {
        [$jar] = self::sign_in('manager', 'manager-password');
        [$status, , $page] = self::request($jar, 'GET', 'tutorials');
        $this->assertSame(200, $status);
        // all but what this shop has no screen for (#146): moving stock between branches (one branch), quotes and
        // invoices, and the time clock (#210, #220; both turned off, as a new shop starts); and posting a notice or the
        // Settings tabs that stay Radiance support's (#275); the shop's own Settings tabs' are back (#320)
        $none = ['transfer', 'quote-invoice', 'time-clock'];
        $this->assertSame(['notices', 'bir-setup', 'settings-email'], \Radiance\Tutorials::SYSTEM_ONLY);
        $this->assertSame(array_values(array_diff(array_keys(\Radiance\Tutorials::ALL), $none, \Radiance\Tutorials::SYSTEM_ONLY)), self::ids($page));
        $this->assertStringContainsString('class="rpos-tutorials-footer"', $page, 'the footer links here');
        [, , $sales] = self::request($jar, 'GET', 'sales');
        $this->assertStringContainsString('data-rpos-tutorials-offer="sales"', $sales);
        $this->assertStringContainsString('id="new_item_button"', $sales, 'the owner has New Item');
        $this->assertStringContainsString('id="new_customer_button"', $sales, 'and New Customer');
        foreach (['benta', 'sc-pwd', 'return'] as $id) {
            $this->assertStringContainsString('tutorials/show/' . $id . '"', $sales, 'Kahera offers ' . $id);
        }
        $this->assertStringNotContainsString('tutorials/show/receiving"', $sales, 'only the page\'s own');
        [, , $receivings] = self::request($jar, 'GET', 'receivings');
        $this->assertStringContainsString('tutorials/show/receiving"', $receivings);
        $this->assertStringContainsString('tutorials/show/supplier-order"', $receivings);
        [, , $config] = self::request($jar, 'GET', 'config');
        // Settings offers its own (#146), the first three: the shop's tabs', the owner's again (#320); Backup is on the
        // Tutorials page
        $this->assertStringContainsString('tutorials/show/settings-receipt"', $config, 'a shop\'s tab: the owner\'s again (#320)');
        $this->assertContains('backup', self::ids($page), 'Backup still downloads');
        $this->assertSame(200, self::request($jar, 'GET', 'tutorials/show/settings-cash', '', ['HX-Request: true'])[0], 'and served to the owner');
        $this->assertStringNotContainsString('tutorials/show/bir-setup"', $config, 'never the Tax tab\'s (#275)');
        [$status] = self::request($jar, 'GET', 'tutorials/show/settings-email', '', ['HX-Request: true']);
        $this->assertSame(404, $status, 'nor the Email pill\'s, served to the owner');
        [, , $office] = self::request($jar, 'GET', 'office');
        $this->assertStringNotContainsString('data-rpos-tutorials-offer', $office, 'a page with none: no offer');

        // one in the slide-over: the video, its steps
        [$status, , $show] = self::request($jar, 'GET', 'tutorials/show/benta', '', ['HX-Request: true']);
        $this->assertSame(200, $status);
        // an English shop: the English video (#142)
        $this->assertMatchesRegularExpression('#<video class="rpos-tutorial-video" src="[^"]*/images/tutorials/benta\.en\.mp4\?v=[0-9a-f]+" poster="[^"]*/images/tutorials/benta\.en\.jpg\?v=[0-9a-f]+"#', $show);
        $this->assertStringContainsString('The shop in the videos is a SAMPLE.', $show);
        $this->assertStringContainsString('<li>Open Register in the menu.</li>', $show, 'the steps as Sinag says them in English');
        // with Sinag's voice (#145): it plays once with its sound, never looped; a button if the browser keeps it muted
        $this->assertMatchesRegularExpression('#<video class="rpos-tutorial-video"[^>]* controls playsinline preload="auto" data-rpos-tutorial-play#', $show);
        $this->assertStringNotContainsString(' loop ', $show);
        $this->assertStringContainsString('data-rpos-tutorial-unmute', $show);
        $this->assertSame(9, substr_count($show, '<li>'), 'its steps, as Sinag says them');
        $this->assertStringNotContainsString('<html', $show, 'a fragment');
        [$status, , $full] = self::request($jar, 'GET', 'tutorials/show/benta');
        $this->assertSame(200, $status);
        $this->assertStringContainsString('<html', $full, 'without HTMX: a page of its own');
        $this->assertSame(404, self::request($jar, 'GET', 'tutorials/show/nope')[0]);
        $this->assertSame(404, self::request($jar, 'GET', 'tutorials/show/..%2F..%2Fcore%2FAuth')[0]);
    }

    public function test_radiance_support_has_the_settings_and_notices_ones(): void
    {
        $jar = sys_get_temp_dir() . '/rpos-tutorials-jar-' . bin2hex(random_bytes(4));
        [$status] = self::request($jar, 'GET', rpos_test_support_path(self::$secret, self::$slug));
        $this->assertSame(302, $status, 'Radiance support signed in');
        [$status, , $page] = self::request($jar, 'GET', 'tutorials');
        $this->assertSame(200, $status);
        $this->assertSame([], array_values(array_diff(array_merge(\Radiance\Tutorials::SYSTEM_ONLY, array_keys(\Radiance\Tutorials::SETTINGS_TABS)), self::ids($page))), 'every Settings tab\'s and Notices\'');
        [, , $config] = self::request($jar, 'GET', 'config');
        $this->assertStringContainsString('tutorials/show/settings-receipt"', $config);
        $this->assertSame(200, self::request($jar, 'GET', 'tutorials/show/settings-email', '', ['HX-Request: true'])[0]);
        @unlink($jar);
    }

    public function test_a_cashier_has_the_cashiers_only(): void
    {
        [$jar] = self::sign_in('carla', 'cashier-password');
        [$status, , $page] = self::request($jar, 'GET', 'tutorials');
        $this->assertSame(200, $status);
        $this->assertSame(['benta', 'sc-pwd', 'return', 'suspend', 'void', 'reprint', 'shortcuts', 'sale-note', 'email-receipt', 'remittance', 'chat', 'profile', 'home-cards'], self::ids($page), 'Kahera, their takings, the chat, their profile: no cash count, no stock, no BIR');
        $this->assertSame(200, self::request($jar, 'GET', 'tutorials/show/benta', '', ['HX-Request: true'])[0]);
        $this->assertSame(404, self::request($jar, 'GET', 'tutorials/show/bir-z', '', ['HX-Request: true'])[0], 'not one of their screens');
        [, , $home] = self::request($jar, 'GET', 'home');
        $this->assertStringContainsString('tutorials/show/chat"', $home, 'Home offers the chat\'s');
        // the register offers New Item / New Customer only to whoever may use them (#152: "403 Unexpected error")
        [, , $register] = self::request($jar, 'GET', 'sales');
        $this->assertStringNotContainsString('id="new_item_button"', $register);
        $this->assertStringNotContainsString('id="new_customer_button"', $register);
    }

    public function test_a_tutorial_picks_up_where_you_stopped_says_watched_and_offers_the_next(): void
    {
        // #224 (owner, 2026-11-07: "yung tutorial walang indication kung watched na. or san sya huling natapos",
        // "walang next?"; dialog: kept per person, Next plays by itself in 5 s with Cancel)
        [$jar, $token] = self::sign_in('carla', 'cashier-password');
        [, , $page] = self::request($jar, 'GET', 'tutorials');
        $ids = self::ids($page);
        [$first, $second] = [$ids[0], $ids[1]];
        $this->assertStringNotContainsString('data-rpos-tutorial-watched', $page);
        $this->assertStringNotContainsString('data-rpos-tutorial-resume>', $page);
        // the player keeps where she stopped
        $post = static fn (string $id, string $seconds): array => self::request($jar, 'POST', 'tutorials/progress/' . $id, http_build_query(['seconds' => $seconds, 'csrf_token' => $token]), ['HX-Request: true']);
        [$status] = $post($first, '42.6');
        $this->assertSame(204, $status);
        [, , $show] = self::request($jar, 'GET', 'tutorials/show/' . $first, '', ['HX-Request: true']);
        $this->assertStringContainsString('data-rpos-tutorial-resume="42.6" data-rpos-tutorial-progress="http://127.0.0.1:' . self::$port . '/' . self::$slug . '/tutorials/progress/' . $first . '"', $show);
        $this->assertStringContainsString('data-rpos-tutorial-restart', $show, 'Start over');
        // Next: the one after it in her list, opened in the slide-over, by itself in 5 s unless cancelled
        $this->assertMatchesRegularExpression('#<a href="[^"]*/tutorials/show/' . preg_quote($second, '#') . '" class="modal-dlg tw-btn tw-btn-primary rpos-tutorial-next-go"#', $show);
        $this->assertStringContainsString('data-rpos-tutorial-next-cancel', $show);
        $this->assertStringContainsString('var left = 5;', $show);
        [, , $page] = self::request($jar, 'GET', 'tutorials');
        $this->assertStringContainsString('Resume at 0:42', $page);
        // under 5 s (the end, Start over) forgets it
        $post($first, '0');
        [, , $show] = self::request($jar, 'GET', 'tutorials/show/' . $first, '', ['HX-Request: true']);
        $this->assertStringContainsString('data-rpos-tutorial-resume="0"', $show);
        [, , $page] = self::request($jar, 'GET', 'tutorials');
        $this->assertStringNotContainsString('Resume at', $page);
        // watched to its end (Certified Radiance's record, #162): Watched on its card and in the player
        self::request($jar, 'POST', 'certification/watched/' . $first, http_build_query(['csrf_token' => $token]), ['HX-Request: true']);
        [, , $page] = self::request($jar, 'GET', 'tutorials');
        $this->assertSame(1, preg_match('#data-rpos-tutorial-card="' . preg_quote($first, '#') . '">.*?</li>#s', $page, $card));
        $this->assertStringContainsString('data-rpos-tutorial-watched><span class="glyphicon glyphicon-ok rpos-icon" aria-hidden="true"></span>Watched</span>', $card[0]);
        [, , $show] = self::request($jar, 'GET', 'tutorials/show/' . $first, '', ['HX-Request: true']);
        $this->assertStringContainsString('data-rpos-tutorial-watched', $show);
        // the last in her list: no Next, a well done
        [, , $show] = self::request($jar, 'GET', 'tutorials/show/' . $ids[count($ids) - 1], '', ['HX-Request: true']);
        $this->assertStringNotContainsString('class="modal-dlg tw-btn tw-btn-primary rpos-tutorial-next-go"', $show);
        $this->assertStringContainsString('last one in your list. Well done!', $show);
        // her place is her own: a shop's PC is shared
        $post($second, '30');
        [$manager] = self::sign_in('manager', 'manager-password');
        [, , $page] = self::request($manager, 'GET', 'tutorials');
        $this->assertStringNotContainsString('Resume at', $page);
        // nothing kept from a bad request: no number, a tutorial she does not have, a GET
        [$status] = $post($first, 'x');
        $this->assertSame(204, $status);
        [$status] = $post('settings-receipt', '30');
        $this->assertSame(204, $status);
        [$status] = self::request($jar, 'GET', 'tutorials/progress/' . $first);
        $this->assertSame(405, $status);
        $db = new PDO('sqlite:' . self::$dir . '/pos.sqlite');
        $this->assertSame([[$second, 30.0]], array_map(static fn (array $r): array => [$r[0], (float) $r[1]], $db->query('SELECT tutorial, seconds FROM rpos_tutorial_progress ORDER BY tutorial')->fetchAll(PDO::FETCH_NUM)));
    }

    public function test_every_answer_and_page_name_their_release_for_sinags_update_notice(): void
    {
        // #129: a page from before a release sees the release on its next answer (X-Rpos-Release, modules/guard), and
        // every page carries its own and where its line's state is read (ts/rpos-update.ts), and Sinag for it
        [, $headers] = self::request(sys_get_temp_dir() . '/rpos-tutorials-jar-none', 'GET', 'login');
        $this->assertSame(\Radiance\Release::id(), $headers['x-rpos-release'] ?? null, 'the sign-in page too');
        [$jar] = self::sign_in('carla', 'cashier-password');
        [, $headers, $page] = self::request($jar, 'GET', 'sales', '', ['HX-Request: true']);
        $this->assertSame(\Radiance\Release::id(), $headers['x-rpos-release'] ?? null, 'an HTMX answer');
        [, , $page] = self::request($jar, 'GET', 'home');
        $this->assertSame(1, preg_match('/<meta name="rpos-update" content="([^"]+)">/', $page, $m));
        $cfg = json_decode(html_entity_decode($m[1], ENT_QUOTES), true);
        $this->assertSame(\Radiance\Release::id(), $cfg['release']);
        $this->assertSame('/rpos-update/state.json', $cfg['url']);
        $this->assertSame(self::$slug, $cfg['shop']);
        $this->assertSame(['title', 'text', 'hold', 'done_title', 'done_text', 'slow', 'refresh'], array_keys($cfg['words']));
        $this->assertStringContainsString('js/rpos-update.js', $page);
        $this->assertStringContainsString('<template id="rpos-update-sinag"><span class="rpos-sinag rpos-update-sinag" data-face="info"', $page);
    }
}

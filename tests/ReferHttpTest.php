<?php
use PHPUnit\Framework\TestCase;

/*
 * Refer & earn through the web server (#171, modules/refer): anyone in the shop (a cashier too) opens the page and gets
 * a link of their own with its QR; Home's card shows until then; the GCash name and number are checked and kept; the
 * referrals and the Referrer badge follow Radiance's answer (run/referrals/status, the admin's file), on the page, in
 * the profile, on the people card and in Employees. A new shop on the built-in server (dev/router.php); its files land
 * in this checkout's dev/ home, as on the host.
 */
require_once __DIR__ . '/../tools/new-shop.php';

final class ReferHttpTest extends TestCase
{
    private static ?array $server = null;
    private static string $slug = '';
    private static string $dir = '';
    private static int $port = 0;
    private static int $cashier = 0;

    public static function setUpBeforeClass(): void
    {
        if (!function_exists('proc_open') || !function_exists('curl_init')) {
            return;
        }
        self::$slug = 'rpos-refer-test-' . bin2hex(random_bytes(3));
        self::$dir = dirname(__DIR__) . '/dev/tenants/' . self::$slug;
        mkdir(self::$dir, 0700, true);
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::$port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        file_put_contents(self::$dir . '/.env', 'BASE_URL=http://127.0.0.1:' . self::$port . '/' . self::$slug . "/\nENV=local\nDB_DRIVER=sqlite\n");
        rpos_new_shop_build(self::$dir . '/pos.sqlite', ['company' => 'Refer Test', 'address' => 'Lipa City', 'phone' => '0917 123 4567', 'email' => '', 'location' => '',
            'admin_username' => 'manager', 'admin_password_hash' => password_hash('manager-password', PASSWORD_BCRYPT, ['cost' => 4])], dirname(__DIR__));
        $db = new PDO('sqlite:' . self::$dir . '/pos.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $db->exec("UPDATE app_config SET value = 'en-US' WHERE key = 'language_code'");
        $db->exec("UPDATE app_config SET value = 'english' WHERE key = 'language'");
        // a cashier: Home and Sales only
        $db->exec("INSERT INTO people (first_name, last_name, phone_number, email, address_1, address_2, city, state, zip, country, comments) VALUES ('Carla', 'Cruz', '', '', '', '', '', '', '', '', '')");
        self::$cashier = (int) $db->lastInsertId();
        $db->prepare("INSERT INTO employees (username, password, person_id, hash_version, language, language_code) VALUES ('carla', ?, ?, 2, '', '')")->execute([password_hash('cashier-password', PASSWORD_BCRYPT, ['cost' => 4]), self::$cashier]);
        foreach ([['home', 'both'], ['sales', 'home']] as [$permission, $group]) {
            $db->prepare('INSERT INTO grants (permission_id, person_id, menu_group) VALUES (?, ?, ?)')->execute([$permission, self::$cashier, $group]);
        }
        $db = null;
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
        $run = dirname(__DIR__) . '/dev/run/referrals';
        foreach ([self::$dir, $run . '/people/' . self::$slug] as $dir) {
            if (self::$slug !== '' && is_dir($dir)) {
                $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
                foreach ($it as $f) {
                    $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
                }
                rmdir($dir);
            }
        }
        if (self::$slug !== '') {
            @unlink($run . '/status/' . self::$slug . '.json');
        }
        foreach (glob(sys_get_temp_dir() . '/rpos-refer-jar-*') ?: [] as $jar) {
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
        $jar = sys_get_temp_dir() . '/rpos-refer-jar-' . bin2hex(random_bytes(4));
        [, , $page] = self::request($jar, 'GET', 'login');
        preg_match('/name="csrf_token" value="([0-9a-f]+)"/', $page, $m);
        [$status] = self::request($jar, 'POST', 'login/submit', http_build_query(['username' => $username, 'password' => $password, 'csrf_token' => $m[1] ?? '']));
        TestCase::assertSame(302, $status, 'signed in as ' . $username);
        [, , $page] = self::request($jar, 'GET', 'home');
        preg_match('/<meta name="csrf-token" content="([0-9a-f]+)"/', $page, $m);

        return [$jar, $m[1] ?? ''];
    }

    private static function people_dir(): string
    {
        return dirname(__DIR__) . '/dev/run/referrals/people/' . self::$slug;
    }

    /**
     * #179: Home's "For you" band comes under the dashboard's first band (the notices first), with the setup list, the
     * promos and Home's tutorials ("Watch how to use Home"); a promo hidden for now goes for that person only
     */
    public function test_home_puts_the_promos_under_the_dashboard_and_one_may_hide_them_for_a_while(): void
    {
        [$jar, $token] = self::sign_in('manager', 'manager-password');
        [, , $home] = self::request($jar, 'GET', 'home');
        $band = strpos($home, 'data-rpos-home-foryou');
        $this->assertNotFalse($band, 'the band');
        $this->assertLessThan($band, (int) strpos($home, 'rpos-home-panel-notices'), 'the notices come first');
        $this->assertGreaterThan($band, (int) strpos($home, 'rpos-home-panel-news'), 'the rest after it');
        $this->assertGreaterThan($band, (int) strpos($home, 'data-rpos-refer-offer'), 'Refer & earn in it');
        $this->assertGreaterThan($band, (int) strpos($home, 'home/checklist'), 'the setup list in it');
        $this->assertGreaterThan($band, (int) strpos($home, 'data-rpos-tutorials-offer="home"'), 'Home\'s tutorials in it, not under the top bar');
        $this->assertSame(1, substr_count($home, 'data-rpos-tutorials-offer='), 'once');
        $this->assertStringContainsString('Watch how to use Home', $home);
        $this->assertStringContainsString('<span class="glyphicon glyphicon-link rpos-icon" aria-hidden="true"></span>Get your link', $home, 'its button, its icon');

        // hidden for now: the card goes (the empty answer takes its place) and Sinag says where it still is
        [$status, $headers, $body] = self::request($jar, 'POST', 'home/hide', http_build_query(['card' => 'refer', 'csrf_token' => $token]), ['HX-Request: true']);
        $this->assertSame(200, $status);
        $this->assertSame('', trim($body));
        $toast = json_decode($headers['hx-trigger'] ?? '{}', true)['rpos-toast'] ?? [];
        $this->assertSame('success', $toast['type'] ?? '');
        $this->assertStringStartsWith('Hidden for 30 days.', $toast['message'] ?? '');
        [, , $home] = self::request($jar, 'GET', 'home');
        $this->assertStringNotContainsString('data-rpos-refer-offer', $home);
        $this->assertStringContainsString('data-rpos-home-foryou', $home, 'the rest of the band stays');

        // only for that person: the cashier still has hers
        [$carla] = self::sign_in('carla', 'cashier-password');
        [, , $hers] = self::request($carla, 'GET', 'home');
        $this->assertStringContainsString('data-rpos-refer-offer', $hers);
        $this->assertStringNotContainsString('home/checklist', $hers, 'no setup list for a cashier');

        // only the band's promos
        [, $headers, $body] = self::request($jar, 'POST', 'home/hide', http_build_query(['card' => 'news', 'csrf_token' => $token]), ['HX-Request: true']);
        $this->assertSame('none', $headers['hx-reswap'] ?? '');
        $this->assertStringContainsString('could not be hidden', $headers['hx-trigger'] ?? '');
    }

    public function test_a_cashier_gets_a_link_of_their_own_and_home_offers_it_until_then(): void
    {
        [$jar] = self::sign_in('carla', 'cashier-password');
        [, , $home] = self::request($jar, 'GET', 'home');
        $this->assertStringContainsString('data-rpos-refer-offer', $home, 'the card, before the page is opened');
        $this->assertStringContainsString('Refer &amp; earn ₱500', $home);

        [$status, , $page] = self::request($jar, 'GET', 'refer');
        $this->assertSame(200, $status);
        $this->assertMatchesRegularExpression('#value="https://radianceph\.com/refer/\?c=([23456789A-HJKMNP-Z]{7})"#', $page);
        preg_match('#data-rpos-refer-code>([A-Z0-9]{7})<#', $page, $m);
        $code = $m[1] ?? '';
        $this->assertMatchesRegularExpression(\Radiance\Referrals::CODE, $code);
        $this->assertStringContainsString('data-rpos-qr="https://radianceph.com/refer/?c=' . $code . '"', $page);
        $this->assertStringContainsString('js/lib/qrcode.js', $page);
        $this->assertStringContainsString('js/rpos-qr.js', $page);
        $this->assertStringContainsString('data-rpos-refer-none', $page, 'no referrals yet');
        $this->assertStringContainsString('Your first shop that pays its first month gives you the Bronze badge.', $page);
        $file = self::people_dir() . '/' . self::$cashier . '.json';
        $this->assertFileExists($file);
        $this->assertSame('Carla Cruz', json_decode((string) file_get_contents($file), true)['name']);
        $this->assertSame('Refer Test', json_decode((string) file_get_contents($file), true)['company']);

        // the same link on the next visit; Home's card is gone
        [, , $again] = self::request($jar, 'GET', 'refer');
        $this->assertStringContainsString('data-rpos-refer-code>' . $code . '<', $again);
        [, , $home] = self::request($jar, 'GET', 'home');
        $this->assertStringNotContainsString('data-rpos-refer-offer', $home);

        // the manager's own, a different one
        [$jar2] = self::sign_in('manager', 'manager-password');
        [, , $page2] = self::request($jar2, 'GET', 'refer');
        preg_match('#data-rpos-refer-code>([A-Z0-9]{7})<#', $page2, $m2);
        $this->assertNotSame($code, $m2[1] ?? $code);
    }

    public function test_the_gcash_name_and_number_are_checked_then_kept(): void
    {
        [$jar, $csrf] = self::sign_in('carla', 'cashier-password');
        self::request($jar, 'GET', 'refer');
        [$status, , $page] = self::request($jar, 'POST', 'refer/gcash', http_build_query(['csrf_token' => $csrf, 'gcash_name' => '', 'gcash_number' => '0812']));
        $this->assertSame(422, $status);
        $this->assertStringContainsString('Type the name on the GCash account.', $page);
        $this->assertStringContainsString('A mobile number has 11 digits and starts with 09', $page);
        $this->assertStringContainsString('value="0812"', $page, 'what was typed stays');

        [$status, $headers] = self::request($jar, 'POST', 'refer/gcash', http_build_query(['csrf_token' => $csrf, 'gcash_name' => 'Carla Cruz', 'gcash_number' => '+63 917 555 0101']));
        $this->assertSame(302, $status);
        $this->assertStringEndsWith('refer?saved=1', $headers['location'] ?? '');
        [, , $page] = self::request($jar, 'GET', 'refer?saved=1');
        $this->assertStringContainsString('Saved. Radiance sends what you earn to this GCash.', $page);
        $this->assertStringContainsString('value="0917 555 0101"', $page);
        $kept = json_decode((string) file_get_contents(self::people_dir() . '/' . self::$cashier . '.json'), true);
        $this->assertSame('09175550101', $kept['gcash_number']);
        $this->assertSame('Carla Cruz', $kept['gcash_name']);

        // the log keeps the last 4 digits only
        $db = new PDO('sqlite:' . self::$dir . '/pos.sqlite');
        $summary = (string) $db->query("SELECT summary FROM rpos_activity WHERE action = 'person.referral_gcash' ORDER BY activity_id DESC LIMIT 1")->fetchColumn();
        $this->assertSame('Carla Cruz · …0101', $summary);

        // without the token: refused
        [$status] = self::request($jar, 'POST', 'refer/gcash', http_build_query(['gcash_name' => 'X', 'gcash_number' => '09170000000']));
        $this->assertNotSame(302, $status);
        $this->assertSame('09175550101', json_decode((string) file_get_contents(self::people_dir() . '/' . self::$cashier . '.json'), true)['gcash_number']);
    }

    public function test_radiance_answer_shows_the_referrals_the_pesos_and_the_badge_everywhere(): void
    {
        $dir = dirname(__DIR__) . '/dev/run/referrals/status';
        if (!is_dir($dir)) {
            mkdir($dir, 0700, true);
        }
        file_put_contents($dir . '/' . self::$slug . '.json', json_encode(['at' => '2026-10-31 10:00', 'people' => [(string) self::$cashier => [
            ['id' => 11, 'business' => 'Botika ni Aling Nena', 'city' => 'Tanauan', 'status' => 'paid', 'at' => '2026-09-01', 'paid_at' => '2026-10-05', 'reference' => '…7788', 'amount' => 500],
            ['id' => 12, 'business' => 'Sari-sari ni Mang Ben', 'city' => 'Lipa', 'status' => 'new', 'at' => '2026-10-30'],
        ]]]));
        [$jar] = self::sign_in('carla', 'cashier-password');
        [, , $page] = self::request($jar, 'GET', 'refer');
        $this->assertStringContainsString('Botika ni Aling Nena', $page);
        $this->assertStringContainsString('data-rpos-refer-row="paid"', $page);
        $this->assertStringContainsString('data-rpos-refer-row="new"', $page);
        $this->assertStringContainsString('Sent on 10/05/2026 · Ref. …7788', $page);
        $this->assertStringContainsString('data-rpos-refer-earned>₱500<', $page);
        $this->assertStringContainsString('2 more shops to Silver.', $page);
        $this->assertStringContainsString('rpos-refer-badge rpos-refer-badge-bronze"', $page, 'Bronze earned, not dim');

        // the profile: the badge, and the way to the page
        [, , $profile] = self::request($jar, 'GET', 'home/profile');
        $this->assertStringContainsString('data-rpos-refer-badge="bronze"', $profile);
        $this->assertStringContainsString('Referrer · Bronze', $profile);
        $this->assertStringContainsString('/refer"', $profile);

        // the shop's admin sees it on the person's card and in Employees
        [$jar2] = self::sign_in('manager', 'manager-password');
        [, , $card] = self::request($jar2, 'GET', 'chat/person/' . self::$cashier);
        $this->assertStringContainsString('data-rpos-refer-badge="bronze"', $card);
        [, , $list] = self::request($jar2, 'GET', 'employees/search?limit=10&offset=0', '', ['HX-Request: true']);
        $this->assertStringContainsString('rpos-refer-badge-bronze', $list);
    }

    public function test_help_has_the_question_and_signed_out_goes_to_sign_in(): void
    {
        [$jar] = self::sign_in('carla', 'cashier-password');
        [, , $help] = self::request($jar, 'GET', 'help');
        $this->assertStringContainsString('id="q-refer"', $help);
        $this->assertStringContainsString('How do I earn ₱500 by referring a shop?', $help);

        $jar = sys_get_temp_dir() . '/rpos-refer-jar-' . bin2hex(random_bytes(4));
        [$status, $headers] = self::request($jar, 'GET', 'refer');
        $this->assertSame(302, $status);
        $this->assertStringContainsString('login', $headers['location'] ?? '');
    }
}

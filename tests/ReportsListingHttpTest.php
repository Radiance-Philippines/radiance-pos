<?php
use PHPUnit\Framework\TestCase;

/*
 * The Reports page by subject (#187, modules/reports/views/listing.php) through the web server, on a new shop
 * (dev/router.php): the owner sees the five tiles in order, every report once as a row with a link per view (each report
 * linked exactly once on the page), the BIR forms and the activity log, the "Find a report" box and its script; a stock
 * clerk who sees only their own sales (#96) reads why, and has only the tiles of what they open; someone who may open
 * Reports but none of its reports reads why and who turns them on, with no search box and no tile.
 */
require_once __DIR__ . '/../tools/new-shop.php';
require_once __DIR__ . '/../modules/reports/Report_catalog.php';
require_once __DIR__ . '/../modules/reports/bir/Bir_catalog.php';

final class ReportsListingHttpTest extends TestCase
{
    private static ?array $server = null;
    private static string $slug = '';
    private static string $dir = '';
    private static int $port = 0;

    public static function setUpBeforeClass(): void
    {
        if (!function_exists('proc_open') || !function_exists('curl_init')) {
            return;
        }
        self::$slug = 'rpos-reports-test-' . bin2hex(random_bytes(3));
        self::$dir = dirname(__DIR__) . '/dev/tenants/' . self::$slug;
        mkdir(self::$dir, 0700, true);
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::$port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        file_put_contents(self::$dir . '/.env', 'BASE_URL=http://127.0.0.1:' . self::$port . '/' . self::$slug . "/\nENV=local\nDB_DRIVER=sqlite\n");
        rpos_new_shop_build(self::$dir . '/pos.sqlite', ['company' => 'Reports Test', 'address' => 'Lipa City', 'phone' => '', 'email' => '', 'location' => '',
            'admin_username' => 'manager', 'admin_password_hash' => password_hash('manager-password', PASSWORD_BCRYPT, ['cost' => 4])], dirname(__DIR__));
        $db = new PDO('sqlite:' . self::$dir . '/pos.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $db->exec("UPDATE app_config SET value = 'en-US' WHERE key = 'language_code'");
        $db->exec("UPDATE app_config SET value = 'english' WHERE key = 'language'");
        // a stock clerk (items, stock, receivings; not the whole shop's sales) and someone with Reports and nothing in it
        foreach ([['iris', ['home', 'reports', 'reports_items', 'reports_inventory', 'reports_receivings']], ['nora', ['home', 'reports']]] as [$username, $grants]) {
            $db->prepare("INSERT INTO people (first_name, last_name, phone_number, email, address_1, address_2, city, state, zip, country, comments) VALUES (?, 'Test', '', '', '', '', '', '', '', '', '')")->execute([ucfirst($username)]);
            $person = (int) $db->lastInsertId();
            $db->prepare("INSERT INTO employees (username, password, person_id, hash_version, language, language_code) VALUES (?, ?, ?, 2, '', '')")
                ->execute([$username, password_hash($username . '-password', PASSWORD_BCRYPT, ['cost' => 4]), $person]);
            foreach ($grants as $permission) {
                $db->prepare('INSERT INTO grants (permission_id, person_id, menu_group) VALUES (?, ?, ?)')->execute([$permission, $person, in_array($permission, ['home', 'reports'], true) ? 'home' : '--']);
            }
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
        if (self::$dir !== '' && is_dir(self::$dir)) {
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::$dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($it as $f) {
                $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
            }
            rmdir(self::$dir);
        }
        foreach (glob(sys_get_temp_dir() . '/rpos-reports-jar-*') ?: [] as $jar) {
            @unlink($jar);
        }
    }

    protected function setUp(): void
    {
        if (self::$server === null) {
            $this->markTestSkipped('needs proc_open and curl');
        }
    }

    /** @return array{0: int, 1: string} */
    private static function get(string $jar, string $path): array
    {
        $ch = curl_init('http://127.0.0.1:' . self::$port . '/' . self::$slug . '/' . $path);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_TIMEOUT => 20]);
        $body = (string) curl_exec($ch);

        return [(int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), $body];
    }

    /** The Reports page of a person, signed in */
    private static function page(string $username, string $password): string
    {
        $jar = sys_get_temp_dir() . '/rpos-reports-jar-' . bin2hex(random_bytes(4));
        [, $login] = self::get($jar, 'login');
        preg_match('/name="csrf_token" value="([0-9a-f]+)"/', $login, $m);
        $ch = curl_init('http://127.0.0.1:' . self::$port . '/' . self::$slug . '/login/submit');
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_TIMEOUT => 20, CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query(['username' => $username, 'password' => $password, 'csrf_token' => $m[1] ?? ''])]);
        curl_exec($ch);
        TestCase::assertSame(302, curl_getinfo($ch, CURLINFO_RESPONSE_CODE), 'signed in as ' . $username);
        unset($ch); // the cookie jar is written when the handle goes
        [$status, $page] = self::get($jar, 'reports');
        TestCase::assertSame(200, $status);

        return $page;
    }

    /** @return array<string, int> each report the page links (reports/<name>, reports/bir/<form...>), and how many times */
    private static function links(string $page): array
    {
        preg_match_all('#href="http://127\.0\.0\.1:\d+/[^/]+/reports/([a-z_]+(?:/[a-z_]+(?:\?book=[a-z]+)?)?)"#', $page, $m);

        return array_count_values($m[1]);
    }

    /** @return list<string> the tiles drawn, in order */
    private static function tiles(string $page): array
    {
        preg_match_all('#<section class="rpos-rx-tile rpos-rx-tile-([a-z_]+)#', $page, $m);

        return $m[1];
    }

    public function test_the_owner_has_every_report_once_by_subject(): void
    {
        $page = self::page('manager', 'manager-password');
        $this->assertSame(['sales', 'stock', 'people', 'money_out', 'taxes'], self::tiles($page));
        $this->assertSame(['Sales', 'Items &amp; stock', 'People', 'Money out', 'Taxes &amp; BIR'], array_map('trim', (preg_match_all('#<h2 class="rpos-rx-title"[^>]*>([^<]+)</h2>#', $page, $m) ? $m[1] : [])));
        $links = self::links($page);
        $reports = array_filter(array_keys($links), static fn (string $l): bool => !str_starts_with($l, 'bir/'));
        sort($reports);
        $every = [...Report_catalog::names(), Report_catalog::OPERATIONS_REPORT];
        sort($every);
        $this->assertSame($every, $reports, 'every report of the shop, for its owner');
        $this->assertSame([1], array_values(array_unique($links)), 'each linked once');
        foreach (Bir_catalog::listing(['reports_sales', 'reports_receivings', 'reports_inventory']) as [$path]) {
            $this->assertArrayHasKey($path, $links, $path);
        }
        // a row with one view is the link itself; with more, a chip per view, words beside the icons
        $this->assertMatchesRegularExpression('#<li class="rpos-rx-row is-link"[^>]*><a class="rpos-rx-link" href="[^"]*/reports/inventory_low"><span class="rpos-rx-name"><span class="rpos-rx-label">Low stock</span>#', $page);
        $this->assertMatchesRegularExpression('#<a class="rpos-rx-chip rpos-rx-chip-graph rpos-rx-at-1" href="[^"]*/reports/graphical_summary_sales"><span class="tw-sr-only">Transactions: </span><span class="glyphicon glyphicon-chart-column rpos-icon" aria-hidden="true"></span><span class="rpos-rx-chip-word">Graph</span></a>#', $page);
        $this->assertStringContainsString('<span class="rpos-rx-label">Busy hours</span>', $page);
        $this->assertStringContainsString('<span class="rpos-rx-label">Branches</span>', $page);
        $this->assertMatchesRegularExpression('#data-find="Busy hours \| Operations heatmap[^"]*"#', $page, 'found by its old name');
        // the activity log in Taxes & BIR, with its line; the search box and its script; no empty state
        $this->assertMatchesRegularExpression('#id="rpos-reports-activity"><span class="rpos-rx-name"><span class="rpos-rx-label">Activity log</span><span class="rpos-rx-hint">Kept for BIR#', $page);
        $this->assertStringContainsString('<input type="search" id="rpos-reports-find"', $page);
        $this->assertStringContainsString('placeholder="Find a report"', $page);
        $this->assertStringContainsString('js/rpos-reports.js', $page);
        $this->assertStringContainsString('data-line="No report called “%s”"', $page);
        $this->assertStringNotContainsString('rpos-rx-empty', $page);
        $this->assertStringNotContainsString('rpos-reports-own', $page);
        $this->assertMatchesRegularExpression('#class="rpos-rx-tile rpos-rx-tile-sales is-tall-d"#', $page);
        $this->assertMatchesRegularExpression('#class="rpos-rx-tile rpos-rx-tile-taxes is-wide-d is-wide-t"#', $page);
    }

    public function test_a_clerk_who_sees_only_their_own_sales(): void
    {
        $page = self::page('iris', 'iris-password');
        $this->assertStringContainsString('rpos-reports-own', $page, '#96: why the shop\'s sales are not here');
        $this->assertSame(['stock', 'money_out', 'taxes'], self::tiles($page));
        $links = self::links($page);
        $this->assertSame(['inventory_low', 'inventory_rating', 'inventory_summary', 'detailed_receivings', 'bir/certificates', 'bir/inventory_list'],
            array_values(array_intersect(['inventory_low', 'inventory_rating', 'inventory_summary', 'detailed_receivings', 'bir/certificates', 'bir/inventory_list'], array_keys($links))));
        $this->assertCount(6, $links, 'nothing of the shop\'s sales (Items is)');
        $this->assertStringNotContainsString('id="rpos-reports-activity"', $page, 'no Settings grant');
    }

    public function test_someone_with_no_report_reads_why_and_who_to_ask(): void
    {
        $page = self::page('nora', 'nora-password');
        $this->assertStringContainsString('No reports for you yet', $page);
        $this->assertStringContainsString('Ask the owner to give it to you: Office &gt; Employees &gt; your name &gt; Permissions.', $page);
        $this->assertMatchesRegularExpression('#<a class="rpos-rx-btn rpos-rx-state-action" href="[^"]*/home">#', $page);
        $this->assertSame([], self::tiles($page));
        $this->assertStringNotContainsString('id="rpos-reports-find"', $page);
        $this->assertSame([], self::links($page));
    }
}

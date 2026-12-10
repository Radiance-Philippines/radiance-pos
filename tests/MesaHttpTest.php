<?php
use PHPUnit\Framework\TestCase;

/*
 * Settings > Table (Mesa) through the web server (#392, T2; owner, 2026-11-18): a throwaway shop served by `php -S` with
 * dev/router.php.
 * - the tab shows the switch; off, one line and no list; whoever has Settings turns it on (a toast, the card again); the
 *   cashier (no Settings) is refused on the tab and on every write;
 * - on: the areas strip (Main hall), the empty list with Add Mesa and Add area, the form (a duplicate name, 31 characters,
 *   bad seats refused; saved: a toast and the list lit up), the rows searched ("Nothing matches", never "No Mesa yet"),
 *   paged, Archived / All, archive and restore;
 * - a table with a sale is archived, never deleted, and its sale keeps it;
 * - the areas: added, renamed, ordered, archived (not the last, not with tables in it), restored;
 * - switched off again: the writes answer 409 and nothing is lost.
 */
require_once __DIR__ . '/../tools/new-shop.php';
require_once __DIR__ . '/fixtures/support_pass.php';

final class MesaHttpTest extends TestCase
{
    private static ?array $server = null;
    private static string $slug = '';
    private static string $dir = '';
    private static int $port = 0;
    private static ?PDO $db = null;
    /** @var array{0: string, 1: string}|null */
    private static ?array $owner = null;
    /** the two tables a new shop starts with (Delivery, Take Away), in the default area since migration 0074 */
    private const SEEDED = 2;

    public static function setUpBeforeClass(): void
    {
        if (!function_exists('proc_open') || !function_exists('curl_init')) {
            return;
        }
        self::$slug = 'rpos-mesa-test-' . bin2hex(random_bytes(3));
        self::$dir = dirname(__DIR__) . '/dev/tenants/' . self::$slug;
        mkdir(self::$dir, 0700, true);
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::$port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        file_put_contents(self::$dir . '/.env', 'BASE_URL=http://127.0.0.1:' . self::$port . '/' . self::$slug . "/\nENV=local\nDB_DRIVER=sqlite\nENCRYPTION_KEY=" . bin2hex(random_bytes(32)) . "\n");
        rpos_new_shop_build(self::$dir . '/pos.sqlite', ['company' => 'Mesa Test', 'address' => 'Bacolod', 'phone' => '', 'email' => '', 'location' => '',
            'admin_username' => 'manager', 'admin_password_hash' => password_hash('manager-password', PASSWORD_BCRYPT, ['cost' => 4])], dirname(__DIR__));
        $db = new PDO('sqlite:' . self::$dir . '/pos.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $db->exec("UPDATE app_config SET value = 'en-US' WHERE key = 'language_code'");
        $db->exec("UPDATE app_config SET value = 'english' WHERE key = 'language'");
        $db->exec("INSERT INTO people (person_id, first_name, last_name, phone_number, email, address_1, address_2, city, state, zip, country, comments) VALUES (3, 'Carla', 'Cruz', '', '', '', '', '', '', '', '', '')");
        $db->prepare("INSERT INTO employees (username, password, person_id, deleted, hash_version, language, language_code) VALUES ('carla', ?, 3, 0, 2, '', '')")->execute([password_hash('cashier-password', PASSWORD_BCRYPT, ['cost' => 4])]);
        $db->prepare("INSERT INTO grants (permission_id, person_id, menu_group) SELECT permission_id, 3, 'home' FROM permissions WHERE permission_id IN ('home', 'sales', 'sales_stock')")->execute();
        self::$db = $db;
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
        foreach (glob(sys_get_temp_dir() . '/rpos-mesa-jar-*') ?: [] as $jar) {
            @unlink($jar);
        }
    }

    protected function setUp(): void
    {
        if (self::$server === null) {
            $this->markTestSkipped('needs proc_open and curl');
        }
    }

    private static function request(?string $jar, string $method, string $path, string $body = '', array $headers = []): array
    {
        $ch = curl_init('http://127.0.0.1:' . self::$port . '/' . self::$slug . '/' . $path);
        $got = [];
        $opts = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_HTTPHEADER => $headers, CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HEADERFUNCTION => function ($ch, $h) use (&$got) {
                $p = strpos($h, ':');
                if ($p !== false) {
                    $got[strtolower(trim(substr($h, 0, $p)))][] = trim(substr($h, $p + 1));
                }

                return strlen($h);
            }];
        if ($jar !== null) {
            $opts[CURLOPT_COOKIEJAR] = $jar;
            $opts[CURLOPT_COOKIEFILE] = $jar;
        }
        if ($method === 'POST') {
            $opts[CURLOPT_POSTFIELDS] = $body;
        }
        curl_setopt_array($ch, $opts);
        $out = (string) curl_exec($ch);

        return [(int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), $got, $out];
    }

    /** @return array{0: string, 1: string} the cookie jar and the page's CSRF token */
    private static function sign_in(string $username, string $password): array
    {
        $jar = sys_get_temp_dir() . '/rpos-mesa-jar-' . bin2hex(random_bytes(4));
        [, , $page] = self::request($jar, 'GET', 'login');
        preg_match('/name="csrf_token" value="([0-9a-f]+)"/', $page, $m);
        [$status] = self::request($jar, 'POST', 'login/submit', http_build_query(['username' => $username, 'password' => $password, 'csrf_token' => $m[1] ?? '']));
        TestCase::assertSame(302, $status);
        [, , $page] = self::request($jar, 'GET', 'home');
        preg_match('/<meta name="csrf-token" content="([0-9a-f]+)"/', $page, $m);

        return [$jar, $m[1] ?? ''];
    }

    private static function owner(): array
    {
        return self::$owner ??= self::sign_in('manager', 'manager-password');
    }

    private static function post(array $who, string $path, array $fields): array
    {
        return self::request($who[0], 'POST', $path, http_build_query($fields), ['X-CSRF-Token: ' . $who[1], 'HX-Request: true']);
    }

    private static function get(array $who, string $path): array
    {
        return self::request($who[0], 'GET', $path, '', ['HX-Request: true']);
    }

    private static function toast(array $headers): string
    {
        $events = json_decode((string) ($headers['hx-trigger'][0] ?? ''), true);

        return is_array($events) ? (string) ($events['rpos-toast']['message'] ?? '') : '';
    }

    private static function events(array $headers): array
    {
        $events = json_decode((string) ($headers['hx-trigger'][0] ?? ''), true);

        return is_array($events) ? $events : [];
    }

    private static function value(string $sql): mixed
    {
        return self::$db->query($sql)->fetchColumn();
    }

    private static function table_fields(array $over = []): array
    {
        return $over + ['name' => 'Mesa 1', 'area_id' => (string) self::value("SELECT area_id FROM rpos_table_areas WHERE name = 'Main hall'"), 'seats' => '4', 'shape' => 'round', 'rpos_action' => 'submit'];
    }

    public function test_the_tab_off_says_what_it_does_and_the_cashier_is_refused(): void
    {
        $owner = self::owner();
        [$status, , $tab] = self::request($owner[0], 'GET', 'config/tab/table');
        $this->assertSame(200, $status);
        $this->assertStringContainsString('id="dinner_table_enable"', $tab, 'the switch');
        $this->assertStringContainsString('Use tables', $tab);
        $this->assertStringContainsString('Turn this on to set up areas and tables', $tab, 'one line on what turning it on does');
        $this->assertStringNotContainsString('id="mesa-table"', $tab, 'no list while off');
        $this->assertStringNotContainsString('config/mesa_table/0', $tab);

        [$status] = self::get($owner, 'config/mesa_rows');
        $this->assertSame(409, $status, 'the rows are not there while off');

        $cashier = self::sign_in('carla', 'cashier-password');
        [$status] = self::request($cashier[0], 'GET', 'config/tab/table');
        $this->assertSame(403, $status, 'no Settings: no tab');
        [$status] = self::post($cashier, 'config/save_tables', ['dinner_table_enable' => '1']);
        $this->assertSame(403, $status);
        [$status] = self::post($cashier, 'config/save_mesa_table/0', self::table_fields());
        $this->assertSame(403, $status);
        [$status] = self::get($cashier, 'config/mesa_rows');
        $this->assertSame(403, $status);
        $this->assertSame(self::SEEDED, (int) self::value('SELECT COUNT(*) FROM dinner_tables'), 'nothing was made');
    }

    public function test_turning_it_on_shows_the_strip_and_an_empty_list_with_its_next_steps(): void
    {
        $owner = self::owner();
        [$status, $headers, $card] = self::post($owner, 'config/save_tables', ['dinner_table_enable' => '1']);
        $this->assertSame(200, $status);
        $this->assertSame('Tables are on. Add your areas and tables.', self::toast($headers));
        $this->assertSame('none', $headers['hx-reswap'][0] ?? '');
        $this->assertStringContainsString('hx-swap-oob="true"', $card);
        $this->assertSame('1', self::value("SELECT value FROM app_config WHERE key = 'dinner_table_enable'"));

        [, , $tab] = self::request($owner[0], 'GET', 'config/tab/table');
        $this->assertStringContainsString('id="mesa-table"', $tab, 'the list');
        $this->assertStringContainsString('Delivery', $tab, 'a new shop keeps its two tables, now in the default area');
        $this->assertStringContainsString('config/mesa_table/0', $tab, 'Add Mesa');
        $this->assertStringContainsString('config/mesa_area/0', $tab, 'Add area');
        $this->assertStringContainsString('config/mesa_areas', $tab, 'Manage areas');
        $this->assertStringContainsString('Main hall', $tab, 'the default area as a chip');
        $this->assertStringContainsString('All areas', $tab);
        $this->assertStringContainsString('name="status"', $tab, 'Active / Archived / All');
        $this->assertStringContainsString('rpos-icon', $tab, 'icons on the buttons');

        // nothing active: the list says "No Mesa yet." with its next steps; archived, they are still there
        $ids = array_map('strval', self::$db->query('SELECT dinner_table_id FROM dinner_tables')->fetchAll(PDO::FETCH_COLUMN));
        self::post($owner, 'config/archive_mesa_tables', ['ids' => $ids]);
        [, , $empty] = self::get($owner, 'config/mesa_rows');
        $this->assertStringContainsString('No Mesa yet.', $empty);
        $this->assertStringContainsString('data-total="0"', $empty);
        $this->assertStringContainsString('config/mesa_table/0', $empty, 'Add Mesa in the empty list');
        $this->assertStringNotContainsString('Nothing matches', $empty, 'empty is not "no results"');
        [, , $archived] = self::get($owner, 'config/mesa_rows?status=archived');
        $this->assertStringContainsString('data-total="' . self::SEEDED . '"', $archived);
        $this->assertStringContainsString('Nothing matches', self::get($owner, 'config/mesa_rows?status=archived&search=zzz')[2]);
    }

    public function test_a_table_is_added_checked_edited_searched_paged_and_archived(): void
    {
        $owner = self::owner();
        self::post($owner, 'config/save_tables', ['dinner_table_enable' => '1']);
        [, , $form] = self::get($owner, 'config/mesa_table/0');
        foreach (['name="name"', 'name="area_id"', 'name="seats"', 'name="shape"', 'maxlength="30"', 'Main hall'] as $needle) {
            $this->assertStringContainsString($needle, $form, $needle);
        }

        // what is refused: the form again, each problem named, nothing saved
        [, , $empty] = self::post($owner, 'config/save_mesa_table/0', self::table_fields(['name' => '', 'seats' => '0']));
        $this->assertStringContainsString('Type the name of the Mesa.', $empty);
        $this->assertStringContainsString('Seats must be a whole number from 1 to 99.', $empty);
        [, , $long] = self::post($owner, 'config/save_mesa_table/0', self::table_fields(['name' => str_repeat('a', 31)]));
        $this->assertStringContainsString('Use 30 characters or fewer.', $long);
        $this->assertSame(self::SEEDED, (int) self::value('SELECT COUNT(*) FROM dinner_tables'), 'nothing saved');

        // saved
        [$status, $headers] = self::post($owner, 'config/save_mesa_table/0', self::table_fields(['name' => str_repeat('b', 30)]));
        $this->assertSame(200, $status);
        $this->assertSame('Mesa ' . str_repeat('b', 30) . ' added.', self::toast($headers));
        $events = self::events($headers);
        $this->assertSame('mesa', $events['rpos-table-refresh']['table']);
        $this->assertTrue($events['rpos-dialog-close']);
        $id = (int) self::value("SELECT dinner_table_id FROM dinner_tables WHERE name = '" . str_repeat('b', 30) . "'");
        $this->assertGreaterThan(0, $id);
        $this->assertSame((string) $id, $events['rpos-table-refresh']['highlight']);
        [, , $dup] = self::post($owner, 'config/save_mesa_table/0', self::table_fields(['name' => strtoupper(str_repeat('b', 30))]));
        $this->assertStringContainsString('is there already.', $dup, 'a duplicate, case aside');

        // edit: its own name is fine, the seats change
        [, , $edit] = self::get($owner, 'config/mesa_table/' . $id);
        $this->assertStringContainsString('value="' . str_repeat('b', 30) . '"', $edit);
        [$status, $headers] = self::post($owner, 'config/save_mesa_table/' . $id, self::table_fields(['name' => str_repeat('b', 30), 'seats' => '8', 'shape' => 'long']));
        $this->assertSame(200, $status);
        $this->assertStringContainsString('saved.', self::toast($headers));
        $this->assertSame('8|long', self::value("SELECT seats || '|' || shape FROM dinner_tables WHERE dinner_table_id = $id"));

        // 30 more, then the list is paged, searched, narrowed to an area
        foreach (range(1, 30) as $n) {
            self::post($owner, 'config/save_mesa_table/0', self::table_fields(['name' => 'Mesa ' . $n]));
        }
        [$status, , $rows] = self::get($owner, 'config/mesa_rows?limit=10');
        $this->assertSame(200, $status);
        $this->assertStringContainsString('data-total="31"', $rows);
        $this->assertStringContainsString('page-link', $rows, 'paginated');
        $this->assertSame(10, substr_count($rows, 'data-uniqueid='), 'a page of 10');
        [, , $found] = self::get($owner, 'config/mesa_rows?search=' . rawurlencode('Mesa 17'));
        $this->assertStringContainsString('data-total="1"', $found);
        [, , $none] = self::get($owner, 'config/mesa_rows?search=zzzz');
        $this->assertStringContainsString('Nothing matches', $none, 'no results');
        $this->assertStringNotContainsString('No Mesa yet.', $none, 'never "none yet" when a search returned zero');

        // archive one: gone from Active, in Archived, restore brings it back
        [$status, $headers, $after] = self::post($owner, 'config/archive_mesa_tables', ['id' => (string) $id]);
        $this->assertSame(200, $status);
        $this->assertSame('Moved to Archived: 1.', self::toast($headers));
        $this->assertStringContainsString('data-total="30"', $after);
        $this->assertSame(1, (int) self::value("SELECT deleted FROM dinner_tables WHERE dinner_table_id = $id"), 'archived, the row is there');
        [, , $archived] = self::get($owner, 'config/mesa_rows?status=archived');
        $this->assertStringContainsString('data-total="' . (self::SEEDED + 1) . '"', $archived);
        $this->assertStringContainsString('restore_mesa_tables', $archived);
        [, , $all] = self::get($owner, 'config/mesa_rows?status=all');
        $this->assertStringContainsString('data-total="' . (self::SEEDED + 31) . '"', $all);
        [, $headers] = self::post($owner, 'config/restore_mesa_tables', ['ids' => [(string) $id]]);
        $this->assertSame('Restored: 1.', self::toast($headers));
        $this->assertSame(0, (int) self::value("SELECT deleted FROM dinner_tables WHERE dinner_table_id = $id"));
        [$status] = self::get($owner, 'config/mesa_table/99999');
        $this->assertSame(404, $status);
    }

    public function test_a_table_with_a_sale_is_archived_never_deleted(): void
    {
        $owner = self::owner();
        self::post($owner, 'config/save_tables', ['dinner_table_enable' => '1']);
        self::post($owner, 'config/save_mesa_table/0', self::table_fields(['name' => 'Sold table']));
        $id = (int) self::value("SELECT dinner_table_id FROM dinner_tables WHERE name = 'Sold table'");
        self::$db->exec("INSERT INTO sales (employee_id, dinner_table_id, sale_status) VALUES (1, $id, 0)");
        [, $headers] = self::post($owner, 'config/archive_mesa_tables', ['id' => (string) $id]);
        $this->assertSame('Moved to Archived: 1.', self::toast($headers));
        $this->assertSame(1, (int) self::value("SELECT deleted FROM dinner_tables WHERE dinner_table_id = $id"));
        $this->assertSame($id, (int) self::value('SELECT dinner_table_id FROM sales WHERE dinner_table_id IS NOT NULL ORDER BY sale_id DESC LIMIT 1'), 'the sale keeps its table');
    }

    public function test_the_areas_are_added_renamed_ordered_archived_and_restored(): void
    {
        $owner = self::owner();
        self::post($owner, 'config/save_tables', ['dinner_table_enable' => '1']);
        [, , $manage] = self::get($owner, 'config/mesa_areas');
        $this->assertStringContainsString('Main hall', $manage);
        $this->assertStringContainsString('save_mesa_area/0', $manage, 'the Add row');

        [, $headers, $body] = self::post($owner, 'config/save_mesa_area/0', ['name' => 'Terrace', 'from' => 'manage']);
        $this->assertSame('Area Terrace added.', self::toast($headers));
        $this->assertStringContainsString('Terrace', $body);
        $this->assertStringContainsString('id="rpos-mesa-areas"', $body, 'the strip redrawn out of band');
        [, , $dup] = self::post($owner, 'config/save_mesa_area/0', ['name' => 'terrace', 'from' => 'manage']);
        $this->assertStringContainsString('An area named terrace is there already.', $dup);
        [, , $form] = self::post($owner, 'config/save_mesa_area/0', ['name' => '', 'from' => 'form']);
        $this->assertStringContainsString('Type the name of the area.', $form);
        [, $headers] = self::post($owner, 'config/save_mesa_area/0', ['name' => 'Bar']);
        $this->assertTrue(self::events($headers)['rpos-dialog-close'], 'the Add area form closes');

        $terrace = (int) self::value("SELECT area_id FROM rpos_table_areas WHERE name = 'Terrace'");
        $bar = (int) self::value("SELECT area_id FROM rpos_table_areas WHERE name = 'Bar'");
        [, $headers] = self::post($owner, 'config/save_mesa_area/' . $terrace, ['name' => 'Roof', 'from' => 'manage']);
        $this->assertSame('Area renamed to Roof.', self::toast($headers));
        self::post($owner, 'config/move_mesa_area/' . $bar, ['by' => '-1']);
        $this->assertSame(['Main hall', 'Bar', 'Roof'], self::$db->query('SELECT name FROM rpos_table_areas WHERE deleted = 0 ORDER BY sort')->fetchAll(PDO::FETCH_COLUMN));

        // an area with a table in it is not archived; an empty one is, and restored
        self::post($owner, 'config/save_mesa_table/0', self::table_fields(['name' => 'Roof 1', 'area_id' => (string) $terrace]));
        [, $headers] = self::post($owner, 'config/archive_mesa_area/' . $terrace, []);
        $this->assertSame('That area still has tables. Move or archive them first.', self::toast($headers));
        $this->assertSame(0, (int) self::value("SELECT deleted FROM rpos_table_areas WHERE area_id = $terrace"));
        [, $headers] = self::post($owner, 'config/archive_mesa_area/' . $bar, []);
        $this->assertSame('Area Bar archived.', self::toast($headers));
        $this->assertSame(1, (int) self::value("SELECT deleted FROM rpos_table_areas WHERE area_id = $bar"), 'archived, kept');
        [, , $manage] = self::get($owner, 'config/mesa_areas');
        $this->assertStringContainsString('restore_mesa_area/' . $bar, $manage);
        [, $headers] = self::post($owner, 'config/restore_mesa_area/' . $bar, []);
        $this->assertSame('Area Bar is back.', self::toast($headers));

        // move the table into another area, in bulk
        [, , $move] = self::get($owner, 'config/mesa_move?ids%5B%5D=' . (int) self::value("SELECT dinner_table_id FROM dinner_tables WHERE name = 'Roof 1'"));
        $this->assertStringContainsString('name="area_id"', $move);
        [, $headers] = self::post($owner, 'config/move_mesa_tables', ['ids' => [(string) (int) self::value("SELECT dinner_table_id FROM dinner_tables WHERE name = 'Roof 1'")], 'area_id' => (string) $bar]);
        $this->assertSame('Moved: 1.', self::toast($headers));
        $this->assertSame($bar, (int) self::value("SELECT area_id FROM dinner_tables WHERE name = 'Roof 1'"));
        [, , $rows] = self::get($owner, 'config/mesa_rows?area=' . $bar);
        $this->assertStringContainsString('Roof 1', $rows, 'the list narrowed to an area');
    }

    public function test_off_again_the_writes_answer_409_and_nothing_is_lost(): void
    {
        $owner = self::owner();
        self::post($owner, 'config/save_tables', ['dinner_table_enable' => '1']);
        self::post($owner, 'config/save_mesa_table/0', self::table_fields(['name' => 'Kept table']));
        $before = (int) self::value('SELECT COUNT(*) FROM dinner_tables WHERE deleted = 0');
        [$status, $headers, $card] = self::post($owner, 'config/save_tables', []);
        $this->assertSame(200, $status);
        $this->assertSame('Tables are off. What you made is kept.', self::toast($headers));
        $this->assertStringNotContainsString('id="mesa-table"', $card);
        $this->assertSame($before, (int) self::value('SELECT COUNT(*) FROM dinner_tables WHERE deleted = 0'), 'nothing archived or deleted');
        [$status, $headers] = self::post($owner, 'config/save_mesa_table/0', self::table_fields(['name' => 'Too late']));
        $this->assertSame(409, $status);
        $this->assertSame('Turn on Use tables first.', self::toast($headers));
        [$status] = self::post($owner, 'config/archive_mesa_tables', ['id' => '1']);
        $this->assertSame(409, $status);
        self::post($owner, 'config/save_tables', ['dinner_table_enable' => '1']);
        [, , $rows] = self::get($owner, 'config/mesa_rows?search=Kept');
        $this->assertStringContainsString('Kept table', $rows, 'back on: all of it is back');
    }
}

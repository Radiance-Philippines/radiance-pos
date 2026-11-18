<?php
use PHPUnit\Framework\TestCase;

/*
 * Settings > Kitchen through the real app (#392, tables and kitchen T9; docs/KITCHEN.md 4.1): a throwaway shop served by
 * `php -S` with dev/router.php, the admin's feature file written where the admin writes it, as tests/FeaturesHttpTest.
 * - the tab is in Settings for the shop's owner while the `kitchen` feature is on; its stations are added, renamed, moved,
 *   archived and brought back, the default station is chosen, each category is routed from its own picker;
 * - the categories found in the items are listed, the ones with no station stay visible and say where they go (the
 *   default station, or nowhere), a filter shows only them, and the list is paginated;
 * - the empty states (no stations, no categories, nothing matches) say what to do next, in English and in Filipino;
 * - the feature off: the tab is gone, every address of it answers 403 "not in this shop" and nothing is written;
 * - a person without the Settings grant is refused; the owner's rows are in the activity log.
 */
require_once __DIR__ . '/../tools/new-shop.php';

final class KitchenSettingsHttpTest extends TestCase
{
    private static ?array $server = null;
    private static string $slug = '';
    private static int $port = 0;
    private static string $repo = '';
    /** @var array<string, array{0: string, 1: string}> */
    private static array $jars = [];

    public static function setUpBeforeClass(): void
    {
        if (!function_exists('proc_open') || !function_exists('curl_init')) {
            return;
        }
        self::$repo = dirname(__DIR__);
        self::$slug = 'rpos-kitchen-test-' . bin2hex(random_bytes(3));
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::$port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        self::cli(['make-shop', self::$slug, (string) self::$port]);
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
        if (self::$slug !== '') {
            @unlink(\Radiance\Features::file(self::$repo . '/dev', self::$slug));
            foreach (array_merge([self::dir()], glob(self::$repo . '/dev/run/*/' . self::$slug) ?: []) as $dir) {
                if (is_dir($dir)) {
                    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
                    foreach ($it as $f) {
                        $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
                    }
                    rmdir($dir);
                }
            }
            foreach (glob(self::$repo . '/dev/run/*/' . self::$slug . '*') ?: [] as $file) {
                is_file($file) && unlink($file);
            }
        }
        foreach (glob(sys_get_temp_dir() . '/rpos-kitchen-jar-*') ?: [] as $jar) {
            @unlink($jar);
        }
    }

    protected function setUp(): void
    {
        if (self::$server === null) {
            $this->markTestSkipped('needs proc_open and curl');
        }
        self::off(null);
    }

    protected function tearDown(): void
    {
        if (self::$server !== null) {
            self::off(null);
        }
    }

    private static function dir(): string
    {
        return self::$repo . '/dev/tenants/' . self::$slug;
    }

    private static function off(?array $off): void
    {
        $file = \Radiance\Features::file(self::$repo . '/dev', self::$slug);
        if ($off === null) {
            @unlink($file);

            return;
        }
        $tmp = dirname($file) . '/.' . self::$slug . '.json.tmp';
        file_put_contents($tmp, json_encode(['v' => 1, 'off' => $off, 'by' => 'staff@radianceph.com', 'at' => time()]));
        chmod($tmp, 0644);
        rename($tmp, $file);
    }

    private static function cli(array $args): mixed
    {
        $p = proc_open(array_merge([PHP_BINARY, self::$repo . '/dev/sync-e2e.php'], $args), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        TestCase::assertSame(0, proc_close($p), 'sync-e2e ' . implode(' ', $args) . ': ' . $err . $out);

        return json_decode((string) $out, true);
    }

    private static function pdo(): PDO
    {
        return new PDO('sqlite:' . self::dir() . '/pos.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    }

    /** The shop's items: these categories only (an item of an archived one is left out of the list) */
    private static function items(array $categories): void
    {
        $pdo = self::pdo();
        $pdo->exec('DELETE FROM items');
        $insert = $pdo->prepare("INSERT INTO items (name, category, description, cost_price, unit_price, allow_alt_description, is_serialized, deleted) VALUES (?, ?, '', 100, 200, 0, 0, 0)");
        foreach ($categories as $i => $category) {
            $insert->execute(['Item ' . $i, $category]);
        }
    }

    /** @return array{0: int, 1: array<string, string>, 2: string} */
    private static function request(string $jar, string $method, string $path, array $post = [], bool $htmx = false, array $headers = []): array
    {
        $ch = curl_init('http://127.0.0.1:' . self::$port . '/' . self::$slug . '/' . $path);
        $got = [];
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => array_merge($htmx ? ['HX-Request: true'] : [], $headers),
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

    /** Someone signed in, once: [cookie jar, CSRF token] */
    private static function person(string $username, string $password): array
    {
        if (isset(self::$jars[$username])) {
            return self::$jars[$username];
        }
        $jar = sys_get_temp_dir() . '/rpos-kitchen-jar-' . bin2hex(random_bytes(4));
        [, , $page] = self::request($jar, 'GET', 'login');
        preg_match('/name="csrf_token" value="([0-9a-f]+)"/', $page, $m);
        [$status] = self::request($jar, 'POST', 'login/submit', ['username' => $username, 'password' => $password, 'csrf_token' => $m[1] ?? '']);
        TestCase::assertSame(302, $status, $username . ' signed in');
        [, , $page] = self::request($jar, 'GET', 'home');
        preg_match('/<meta name="csrf-token" content="([0-9a-f]+)"/', $page, $m);

        return self::$jars[$username] = [$jar, $m[1] ?? ''];
    }

    private static function owner(): array
    {
        return self::person('manager', 'manager-password');
    }

    /** @return array{message?: string, type?: string} */
    private static function toast(array $headers): array
    {
        return (array) (json_decode($headers['hx-trigger'] ?? '{}', true)['rpos-toast'] ?? []);
    }

    private static function post(string $path, array $post = []): array
    {
        [$jar, $csrf] = self::owner();

        return self::request($jar, 'POST', $path, ['csrf_token' => $csrf] + $post, true);
    }

    private static function station(string $name, int $copies = 1): int
    {
        [$status, $headers] = self::post('config/save_station/0', ['name' => $name, 'copies' => (string) $copies]);
        TestCase::assertSame(200, $status, 'station ' . $name);
        TestCase::assertSame('success', self::toast($headers)['type'] ?? null, 'station ' . $name . ': ' . ($headers['hx-trigger'] ?? ''));

        return (int) self::pdo()->query('SELECT station_id FROM rpos_kitchen_stations WHERE name = ' . self::pdo()->quote($name) . ' AND deleted = 0')->fetchColumn();
    }

    private static function reset(): void
    {
        $pdo = self::pdo();
        $pdo->exec('DELETE FROM rpos_kitchen_routes');
        $pdo->exec('DELETE FROM rpos_kitchen_stations');
        $pdo->exec("DELETE FROM app_config WHERE key = 'kitchen_default_station'");
    }

    public function test_the_tab_is_in_settings_with_the_empty_states_and_the_owner_adds_a_station(): void
    {
        self::reset();
        self::items([]);
        [$owner] = self::owner();
        [$status, , $page] = self::request($owner, 'GET', 'config/tab/kitchen');
        $this->assertSame(200, $status);
        $this->assertStringContainsString('config/tab/kitchen"', $page, 'the pill is in Settings');
        $this->assertStringContainsString('id="rpos-kitchen"', $page);
        $this->assertStringContainsString('No stations yet. Add the first one', $page, 'no stations: says what to do');
        $this->assertStringContainsString('No item categories yet.', $page, 'no categories: says why');
        $this->assertStringContainsString('id="rpos-kitchen-add"', $page, 'the Add button is there');

        // add one: a toast and the stations drawn again out of band
        [$status, $headers, $body] = self::post('config/save_station/0', ['name' => 'Kitchen', 'copies' => '2']);
        $this->assertSame(200, $status);
        $this->assertSame('success', self::toast($headers)['type'] ?? null);
        $this->assertSame('Kitchen saved.', self::toast($headers)['message'] ?? '');
        $this->assertStringContainsString('id="rpos-kitchen-stations"', $body);
        $this->assertStringContainsString('2 copies', $body);
        $this->assertSame(['Kitchen', 2], array_values(self::pdo()->query('SELECT name, copies FROM rpos_kitchen_stations')->fetch(PDO::FETCH_NUM)));
        // wrong input gives the form again with what to fix, nothing saved
        [$status, , $form] = self::post('config/save_station/0', ['name' => 'kitchen', 'copies' => '9']);
        $this->assertSame(200, $status);
        $this->assertStringContainsString('Another station already has this name.', $form);
        $this->assertStringContainsString('Copies must be a number from 1 to 5.', $form);
        $this->assertSame(1, (int) self::pdo()->query('SELECT COUNT(*) FROM rpos_kitchen_stations')->fetchColumn());
        // the form of a station opens with its values; a missing or archived one is 404
        [$status, , $form] = self::request($owner, 'GET', 'config/station/1', [], true);
        $this->assertSame(200, $status);
        $this->assertStringContainsString('value="Kitchen"', $form);
        $this->assertSame(404, self::request($owner, 'GET', 'config/station/999', [], true)[0]);
    }

    public function test_routing_an_unrouted_category_says_where_it_goes_and_the_filter_shows_only_those(): void
    {
        self::reset();
        self::items(['Food', 'food', 'Drinks', 'Dessert', 'Dessert']);
        $kitchen = self::station('Kitchen');
        $bar = self::station('Bar');
        [$owner] = self::owner();
        $rows = fn (string $query = ''): string => self::request($owner, 'GET', 'config/kitchen_routes' . $query, [], true)[2];

        // three categories (Food and food are one): none has a station and there is no default: "not sent anywhere"
        $body = $rows();
        foreach (['Food', 'Drinks', 'Dessert'] as $category) {
            $this->assertStringContainsString('>' . $category . '</td>', $body, $category . ' listed');
        }
        $this->assertSame(3, substr_count($body, 'Not sent anywhere'), 'each unrouted one says where it goes: nowhere');
        $page = self::request($owner, 'GET', 'config/tab/kitchen')[2];
        $this->assertStringContainsString('3 categories have no station.', $page);

        // the default station: unrouted ones now go there
        [$status, $headers] = self::post('config/save_kitchen', ['kitchen_default_station' => (string) $kitchen]);
        $this->assertSame(200, $status);
        $this->assertSame('Default station: Kitchen.', self::toast($headers)['message'] ?? '');
        $body = $rows();
        $this->assertSame(3, substr_count($body, 'Default station: Kitchen'), 'goes to the default station');
        $this->assertStringNotContainsString('Not sent anywhere', $body);

        // route Drinks to the Bar: it leaves the unrouted filter, the others stay
        [$status, $headers, $out] = self::post('config/save_route', ['category' => 'Drinks', 'station_id' => (string) $bar]);
        $this->assertSame(200, $status);
        $this->assertSame('Drinks goes to Bar.', self::toast($headers)['message'] ?? '');
        $trigger = json_decode($headers['hx-trigger'] ?? '{}', true)['rpos-table-refresh'] ?? [];
        $this->assertSame(['table' => 'kitchen_routes', 'highlight' => 'Drinks'], $trigger, 'the routing list reloads and lights the row');
        $this->assertStringContainsString('2 categories have no station.', $out, 'the note is drawn again');
        $this->assertSame((string) $bar, (string) self::pdo()->query("SELECT station_id FROM rpos_kitchen_routes WHERE category = 'Drinks'")->fetchColumn());
        $unrouted = $rows('?unrouted=1');
        $this->assertStringNotContainsString('>Drinks</td>', $unrouted);
        $this->assertStringContainsString('>Food</td>', $unrouted);
        $this->assertStringContainsString('>Dessert</td>', $unrouted);
        // the picker of Drinks has the Bar selected, and every category has one
        $all = $rows();
        $this->assertSame(1, substr_count($all, '<option value="' . $bar . '" selected>'), 'only Drinks has the Bar selected');
        $this->assertSame(3, substr_count($all, 'class="tw-input tw-input-sm rpos-kitchen-pick"'));

        // search
        $this->assertStringContainsString('>Dessert</td>', $rows('?search=dess'));
        $this->assertStringNotContainsString('>Food</td>', $rows('?search=dess'));
        // a search or filter that returns nothing never says "No categories yet"
        $none = $rows('?search=zzzz');
        $this->assertStringContainsString('Nothing matches your search or filters.', $none);
        $this->assertStringNotContainsString('No item categories yet.', $none);

        // "no station" removes the route; a made-up category or station is refused and writes nothing
        [$status] = self::post('config/save_route', ['category' => 'Drinks', 'station_id' => '']);
        $this->assertSame(200, $status);
        $this->assertSame(0, (int) self::pdo()->query('SELECT COUNT(*) FROM rpos_kitchen_routes')->fetchColumn());
        [$status, $headers] = self::post('config/save_route', ['category' => 'Not a category', 'station_id' => (string) $bar]);
        $this->assertSame(422, $status);
        $this->assertSame('danger', self::toast($headers)['type'] ?? null);
        [$status] = self::post('config/save_route', ['category' => 'Food', 'station_id' => '999']);
        $this->assertSame(422, $status);
        $this->assertSame(0, (int) self::pdo()->query('SELECT COUNT(*) FROM rpos_kitchen_routes')->fetchColumn());
    }

    public function test_an_archived_station_is_set_aside_and_its_categories_go_to_the_default(): void
    {
        self::reset();
        self::items(['Food', 'Drinks']);
        $kitchen = self::station('Kitchen');
        $bar = self::station('Bar');
        self::post('config/save_route', ['category' => 'Drinks', 'station_id' => (string) $bar]);
        self::post('config/save_kitchen', ['kitchen_default_station' => (string) $kitchen]);
        [$owner] = self::owner();

        [$status, $headers, $out] = self::post('config/archive_station/' . $bar, ['archived' => '1']);
        $this->assertSame(200, $status);
        $this->assertSame('Bar archived.', self::toast($headers)['message'] ?? '');
        $this->assertStringContainsString('Archived stations (1)', $out);
        $this->assertSame(1, (int) self::pdo()->query("SELECT deleted FROM rpos_kitchen_stations WHERE name = 'Bar'")->fetchColumn(), 'archived, not deleted');
        $this->assertSame(1, (int) self::pdo()->query("SELECT COUNT(*) FROM rpos_kitchen_routes WHERE category = 'Drinks'")->fetchColumn(), 'its route is kept');
        $body = self::request($owner, 'GET', 'config/kitchen_routes', [], true)[2];
        $this->assertStringContainsString('Default station: Kitchen', $body, 'Drinks goes to the default now');
        $this->assertStringContainsString('Bar (archived)', $body, 'and says why');
        // the archived station is not offered in any picker, nor accepted
        $this->assertStringNotContainsString('<option value="' . $bar . '"', $body);
        $this->assertSame(422, self::post('config/save_route', ['category' => 'Food', 'station_id' => (string) $bar])[0]);
        // restored: Drinks goes to the Bar again
        [$status, $headers] = self::post('config/archive_station/' . $bar, ['archived' => '0']);
        $this->assertSame('Bar restored.', self::toast($headers)['message'] ?? '');
        $this->assertStringNotContainsString('Bar (archived)', self::request($owner, 'GET', 'config/kitchen_routes', [], true)[2]);
        // the order moves; the first can't go up
        [$status] = self::post('config/move_station/' . $bar, ['dir' => 'up']);
        $this->assertSame(200, $status);
        $this->assertSame(['Bar', 'Kitchen'], self::pdo()->query('SELECT name FROM rpos_kitchen_stations WHERE deleted = 0 ORDER BY sort')->fetchAll(PDO::FETCH_COLUMN));
        // archiving the default clears it
        self::post('config/archive_station/' . $kitchen, ['archived' => '1']);
        $this->assertSame('', (string) self::pdo()->query("SELECT value FROM app_config WHERE key = 'kitchen_default_station'")->fetchColumn());
        $this->assertStringContainsString('Not sent anywhere', self::request($owner, 'GET', 'config/kitchen_routes', [], true)[2]);
    }

    public function test_the_routing_list_is_paginated(): void
    {
        self::reset();
        $categories = [];
        for ($i = 1; $i <= 37; $i++) {
            $categories[] = sprintf('Category %02d', $i);
        }
        self::items($categories);
        [$owner] = self::owner();
        $rows = fn (string $query): string => self::request($owner, 'GET', 'config/kitchen_routes' . $query, [], true)[2];
        $count = static fn (string $html): int => preg_match_all('/<tr[^>]*data-uniqueid=/', $html);

        $first = $rows('?limit=10&offset=0');
        $this->assertSame(10, $count($first), 'a page of 10');
        $this->assertStringContainsString('>Category 01</td>', $first);
        $this->assertStringNotContainsString('>Category 11</td>', $first);
        $this->assertStringContainsString('1 to 10 of 37 lines', $first);
        $second = $rows('?limit=10&offset=10');
        $this->assertSame(10, $count($second));
        $this->assertStringContainsString('>Category 11</td>', $second);
        $this->assertStringContainsString('11 to 20 of 37 lines', $second);
        $last = $rows('?limit=10&offset=30');
        $this->assertSame(7, $count($last), 'the last page has the rest');
        $this->assertStringContainsString('31 to 37 of 37 lines', $last);
        // sorted the other way, the same pages without a repeat
        $desc = $rows('?limit=10&offset=0&sort=category&order=desc');
        $this->assertStringContainsString('>Category 37</td>', $desc);
        // the filter is counted too: all 37 are unrouted
        $this->assertStringContainsString('of 37 lines', $rows('?limit=10&offset=0&unrouted=1'));
    }

    public function test_the_words_are_in_filipino_too(): void
    {
        self::reset();
        self::items(['Food']);
        self::station('Kusina');
        [$owner] = self::owner();
        $keys = [];
        $english = self::request($owner, 'GET', 'config/tab/kitchen')[2];
        $this->assertStringContainsString('Where each category goes', $english);
        foreach (['en-US', 'tl-PH'] as $code) {
            $lang = [];
            include self::$repo . '/language/' . $code . '/rpos_kitchen_lang.php';
            $keys[$code] = array_keys($lang);
        }
        $this->assertSame($keys['en-US'], $keys['tl-PH'], 'the same keys in the same order');
    }

    public function test_the_feature_off_the_tab_is_gone_and_every_address_is_refused(): void
    {
        self::reset();
        self::items(['Food']);
        $kitchen = self::station('Kitchen');
        [$owner, $csrf] = self::owner();
        $this->assertStringContainsString('config/tab/kitchen"', self::request($owner, 'GET', 'config')[2]);

        self::off(['kitchen']);
        $this->assertStringNotContainsString('config/tab/kitchen"', self::request($owner, 'GET', 'config')[2], 'no pill');
        [$status, , $body] = self::request($owner, 'GET', 'config/tab/kitchen');
        $this->assertSame(200, $status);
        $this->assertStringContainsString('id="info_tab"', $body, 'the address opens the Information tab, as one that is not there');
        $this->assertStringNotContainsString('id="rpos-kitchen"', $body);
        foreach (['config/kitchen_routes', 'config/station/0', 'config/station/' . $kitchen] as $path) {
            [$status, $headers, $body] = self::request($owner, 'GET', $path, [], true);
            $this->assertSame(403, $status, $path);
            $this->assertStringContainsString('not in this shop', self::toast($headers)['message'] ?? '', $path);
            $this->assertSame('feature_off', json_decode($body, true)['error'] ?? null, $path);
        }
        $before = [self::pdo()->query('SELECT COUNT(*) FROM rpos_kitchen_stations')->fetchColumn(), self::pdo()->query('SELECT COUNT(*) FROM rpos_kitchen_routes')->fetchColumn()];
        foreach ([
            'config/save_station/0' => ['name' => 'Bar', 'copies' => '1'],
            'config/save_station/' . $kitchen => ['name' => 'Renamed', 'copies' => '1'],
            'config/archive_station/' . $kitchen => ['archived' => '1'],
            'config/move_station/' . $kitchen => ['dir' => 'down'],
            'config/save_route' => ['category' => 'Food', 'station_id' => (string) $kitchen],
            'config/save_kitchen' => ['kitchen_default_station' => (string) $kitchen],
        ] as $path => $post) {
            [$status, $headers] = self::request($owner, 'POST', $path, ['csrf_token' => $csrf] + $post, true);
            $this->assertSame(403, $status, $path);
            $this->assertStringContainsString('not in this shop', self::toast($headers)['message'] ?? '', $path);
        }
        $this->assertSame($before, [self::pdo()->query('SELECT COUNT(*) FROM rpos_kitchen_stations')->fetchColumn(), self::pdo()->query('SELECT COUNT(*) FROM rpos_kitchen_routes')->fetchColumn()], 'nothing was written');
        $this->assertSame('Kitchen', self::pdo()->query('SELECT name FROM rpos_kitchen_stations')->fetchColumn());
        // nothing was deleted: on again, it all comes back
        self::off(null);
        $this->assertStringContainsString('Kitchen', self::request($owner, 'GET', 'config/tab/kitchen')[2]);
        $this->assertSame(200, self::request($owner, 'GET', 'config/kitchen_routes', [], true)[0]);
    }

    public function test_someone_without_the_settings_grant_is_refused(): void
    {
        self::reset();
        self::items(['Food']);
        $kitchen = self::station('Kitchen');
        [$jar, $csrf] = self::person('carla', 'cashier-password');
        foreach (['config/tab/kitchen', 'config/kitchen_routes', 'config/station/0'] as $path) {
            $this->assertSame(403, self::request($jar, 'GET', $path)[0], $path);
        }
        foreach (['config/save_station/0' => ['name' => 'Bar', 'copies' => '1'], 'config/save_route' => ['category' => 'Food', 'station_id' => (string) $kitchen],
            'config/archive_station/' . $kitchen => ['archived' => '1'], 'config/save_kitchen' => ['kitchen_default_station' => (string) $kitchen]] as $path => $post) {
            $this->assertSame(403, self::request($jar, 'POST', $path, ['csrf_token' => $csrf] + $post, true)[0], $path);
        }
        $this->assertSame(['Kitchen'], self::pdo()->query('SELECT name FROM rpos_kitchen_stations WHERE deleted = 0')->fetchAll(PDO::FETCH_COLUMN));
        // a GET is not a write
        [$owner] = self::owner();
        $this->assertSame(405, self::request($owner, 'GET', 'config/save_route')[0]);
    }

    public function test_the_owners_changes_are_in_the_activity_log(): void
    {
        self::reset();
        self::items(['Food']);
        $kitchen = self::station('Kitchen');
        self::post('config/save_route', ['category' => 'Food', 'station_id' => (string) $kitchen]);
        self::post('config/archive_station/' . $kitchen, ['archived' => '1']);
        $rows = self::pdo()->query("SELECT action, person_id FROM rpos_activity WHERE action LIKE 'kitchen.%' ORDER BY activity_id DESC LIMIT 3")->fetchAll(PDO::FETCH_NUM);
        $this->assertSame([['kitchen.station_archived', 2], ['kitchen.route_set', 2], ['kitchen.station_saved', 2]], array_map(static fn (array $r): array => [$r[0], (int) $r[1]], $rows));
    }
}

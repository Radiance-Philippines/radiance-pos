<?php
use PHPUnit\Framework\TestCase;

/*
 * The item form's "Photos for the scan" over HTTP (#337, step A #338), on a throwaway shop under dev/tenants served by
 * `php -S` with dev/router.php:
 * - the item form shows the section under the form, with its script; a new item's form has none (the Register's and
 *   Receiving's "New item" open the same form: nothing more to do there);
 * - a photo posted to a side: kept under the shop's uploads/item_scan, the section again with it, a toast, the activity
 *   log's item.scan_photo_added; served back as a JPEG to whoever has the Items permission;
 * - a side that isn't one: the section with what to fix, nothing kept; no photo: the same;
 * - Remove: the row kept as removed, the photo no longer served (404), the activity log's item.scan_photo_removed;
 * - a write without the session's CSRF token is refused (403), a GET to a write 405;
 * - a cashier without the Items permission: refused (403) for the section, a photo and a write.
 */
require_once __DIR__ . '/../tools/new-shop.php';

final class ItemScanPhotosHttpTest extends TestCase
{
    private static ?array $server = null;
    private static string $slug = '';
    private static string $dir = '';
    private static int $port = 0;
    private static ?PDO $db = null;
    private static int $item = 0;

    public static function setUpBeforeClass(): void
    {
        if (!function_exists('proc_open') || !function_exists('curl_init') || !function_exists('imagecreatetruecolor')) {
            return;
        }
        self::$slug = 'rpos-scanph-test-' . bin2hex(random_bytes(3));
        self::$dir = dirname(__DIR__) . '/dev/tenants/' . self::$slug;
        mkdir(self::$dir, 0700, true);
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::$port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        file_put_contents(self::$dir . '/.env', 'BASE_URL=http://127.0.0.1:' . self::$port . '/' . self::$slug . "/\nENV=local\nDB_DRIVER=sqlite\n");
        rpos_new_shop_build(self::$dir . '/pos.sqlite', ['company' => 'Scan Photo Test', 'address' => 'Lipa', 'phone' => '', 'email' => '', 'location' => '',
            'admin_username' => 'manager', 'admin_password_hash' => password_hash('manager-password', PASSWORD_BCRYPT, ['cost' => 4])], dirname(__DIR__));
        $db = new PDO('sqlite:' . self::$dir . '/pos.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $db->exec("UPDATE app_config SET value = 'en-US' WHERE key = 'language_code'");
        $db->exec("UPDATE app_config SET value = 'english' WHERE key = 'language'");
        $db->exec("INSERT INTO items (name, category, item_number, description, cost_price, unit_price, allow_alt_description, is_serialized) VALUES ('BIOGESIC 500MG TAB', 'MEDICINE', NULL, '', 300, 500, 0, 0)");
        self::$item = (int) $db->lastInsertId();
        // a cashier: no Items permission
        $db->exec("INSERT INTO people (person_id, first_name, last_name, phone_number, email, address_1, address_2, city, state, zip, country, comments) VALUES (3, 'Carla', 'Cruz', '', '', '', '', '', '', '', '', '')");
        $db->prepare("INSERT INTO employees (username, password, person_id, deleted, hash_version, language, language_code) VALUES ('carla', ?, 3, 0, 2, '', '')")->execute([password_hash('cashier-password', PASSWORD_BCRYPT, ['cost' => 4])]);
        foreach (['home', 'sales'] as $permission) {
            $db->prepare("INSERT INTO grants (permission_id, person_id, menu_group) SELECT permission_id, 3, 'home' FROM permissions WHERE permission_id = ?")->execute([$permission]);
        }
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
        foreach (glob(sys_get_temp_dir() . '/rpos-scanph-jar-*') ?: [] as $jar) {
            @unlink($jar);
        }
        foreach (glob(sys_get_temp_dir() . '/rpos-scanph-up-*') ?: [] as $up) {
            @unlink($up);
        }
    }

    protected function setUp(): void
    {
        if (self::$server === null) {
            $this->markTestSkipped('needs proc_open, curl and GD');
        }
    }

    /**
     * $post: form fields; a CURLFile in it sends multipart
     * @return array{0: int, 1: array<string, string>, 2: string}
     */
    private static function request(string $jar, string $method, string $path, array $post = [], bool $htmx = false, ?string $csrf = null): array
    {
        $ch = curl_init('http://127.0.0.1:' . self::$port . '/' . self::$slug . '/' . $path);
        $got = [];
        $headers = $htmx ? ['HX-Request: true'] : [];
        if ($csrf !== null) {
            $headers[] = 'X-CSRF-Token: ' . $csrf;
        }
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
            $multipart = array_filter($post, static fn ($v): bool => $v instanceof CURLFile) !== [];
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $multipart ? $post : http_build_query($post));
        }
        $body = (string) curl_exec($ch);

        return [(int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), $got, $body];
    }

    /** Signed in as $username: [cookie jar, the session's CSRF token] */
    private static function sign_in(string $username, string $password): array
    {
        $jar = sys_get_temp_dir() . '/rpos-scanph-jar-' . bin2hex(random_bytes(4));
        [, , $page] = self::request($jar, 'GET', 'login');
        preg_match('/name="csrf_token" value="([0-9a-f]+)"/', $page, $m);
        [$status] = self::request($jar, 'POST', 'login/submit', ['username' => $username, 'password' => $password, 'csrf_token' => $m[1] ?? '']);
        TestCase::assertSame(302, $status, 'signed in as ' . $username);
        [, , $page] = self::request($jar, 'GET', 'home');
        preg_match('/<meta name="csrf-token" content="([0-9a-f]+)"/', $page, $m);
        TestCase::assertNotEmpty($m[1] ?? '', 'a session for ' . $username);

        return [$jar, $m[1]];
    }

    private static function photo(int $w, int $h): CURLFile
    {
        $im = imagecreatetruecolor($w, $h);
        imagefilledrectangle($im, 0, 0, $w, $h, imagecolorallocate($im, 200, 40, 40));
        $path = sys_get_temp_dir() . '/rpos-scanph-up-' . bin2hex(random_bytes(4)) . '.jpg';
        imagejpeg($im, $path, 90);

        return new CURLFile($path, 'image/jpeg', 'scan.jpg');
    }

    private static function rows(): array
    {
        return self::$db->query('SELECT photo_id, item_id, kind, file, width, height, created_by, deleted FROM rpos_item_scan_photos ORDER BY photo_id')->fetchAll(PDO::FETCH_ASSOC);
    }

    public function test_the_owner_takes_a_photo_sees_it_and_removes_it(): void
    {
        [$jar, $csrf] = self::sign_in('manager', 'manager-password');
        $id = self::$item;

        // the item form: the section under the form, with its script; a new item is saved first
        [$status, , $form] = self::request($jar, 'GET', 'items/view/' . $id, [], true);
        $this->assertSame(200, $status);
        $this->assertStringContainsString('id="rpos_scan_photos"', $form);
        $this->assertLessThan(strpos($form, 'id="rpos_scan_photos"'), strpos($form, '</form>'), 'outside the item form: each slot posts on its own');
        $this->assertStringContainsString('Photos for the scan', $form);
        $this->assertStringContainsString('js/rpos-scan-photos.js', $form);
        $this->assertStringContainsString('css/rpos-scan-photos.css', $form);
        [, , $new] = self::request($jar, 'GET', 'items/view', [], true);
        $this->assertStringContainsString('id="item_form"', $new);
        $this->assertStringNotContainsString('rpos_scan_photos', $new, "a new item's form stays as it was");

        // a photo of the box's front
        [$status, $headers, $section] = self::request($jar, 'POST', 'items/scan_photo_add/' . $id, ['kind' => 'box_front', 'photo' => self::photo(1200, 900)], true, $csrf);
        $this->assertSame(200, $status);
        $this->assertStringContainsString('Box, front photo saved.', $headers['hx-trigger'] ?? '');
        $rows = self::rows();
        $this->assertCount(1, $rows);
        $this->assertSame([$id, 'box_front', 640, 480, 0], [(int) $rows[0]['item_id'], $rows[0]['kind'], (int) $rows[0]['width'], (int) $rows[0]['height'], (int) $rows[0]['deleted']]);
        $this->assertFileExists(self::$dir . '/uploads/item_scan/' . $rows[0]['file'], "under the shop's own folder");
        $photo = (int) $rows[0]['photo_id'];
        $this->assertStringContainsString('items/scan_photo/' . $photo . '"', $section);
        $this->assertStringContainsString('items/scan_photo_remove/' . $photo . '"', $section);
        $this->assertStringContainsString('Photos: 1 · best 3 to 5', $section);
        $person = (int) self::$db->query("SELECT person_id FROM employees WHERE username = 'manager'")->fetchColumn();
        $this->assertSame($person, (int) $rows[0]['created_by']);
        $log = self::$db->query("SELECT summary, person_id FROM rpos_activity WHERE action = 'item.scan_photo_added' ORDER BY activity_id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        $this->assertSame(['BIOGESIC 500MG TAB · Box, front', $person], [$log['summary'], (int) $log['person_id']]);

        // served back to the Items permission
        [$status, $headers, $jpeg] = self::request($jar, 'GET', 'items/scan_photo/' . $photo);
        $this->assertSame(200, $status);
        $this->assertSame('image/jpeg', $headers['content-type'] ?? '');
        $this->assertStringStartsWith('private', $headers['cache-control'] ?? '');
        $this->assertSame([640, 480], array_slice((array) getimagesizefromstring($jpeg), 0, 2));
        $this->assertSame(404, self::request($jar, 'GET', 'items/scan_photo/99999')[0]);

        // a side that isn't one, no photo: what to fix, nothing kept
        [$status, , $section] = self::request($jar, 'POST', 'items/scan_photo_add/' . $id, ['kind' => 'loose_tablet', 'photo' => self::photo(300, 300)], true, $csrf);
        $this->assertSame(200, $status);
        $this->assertStringContainsString('That side is not one of the photo slots.', $section);
        [, , $section] = self::request($jar, 'POST', 'items/scan_photo_add/' . $id, ['kind' => 'box_back'], true, $csrf);
        $this->assertStringContainsString('No photo came through', $section);
        $this->assertCount(1, self::rows());
        $this->assertSame(404, self::request($jar, 'POST', 'items/scan_photo_add/99999', ['kind' => 'box_front', 'photo' => self::photo(300, 300)], true, $csrf)[0]);

        // the session's token, and POST only
        $this->assertSame(403, self::request($jar, 'POST', 'items/scan_photo_add/' . $id, ['kind' => 'box_back', 'photo' => self::photo(300, 300)], true)[0], 'no CSRF token');
        $this->assertSame(405, self::request($jar, 'GET', 'items/scan_photo_add/' . $id)[0]);
        $this->assertCount(1, self::rows());

        // Remove: kept as removed, no longer served
        [$status, $headers, $section] = self::request($jar, 'POST', 'items/scan_photo_remove/' . $photo, [], true, $csrf);
        $this->assertSame(200, $status);
        $this->assertStringContainsString('Box, front photo removed.', $headers['hx-trigger'] ?? '');
        $this->assertStringContainsString('No photos yet', $section);
        $this->assertSame(1, (int) self::rows()[0]['deleted']);
        $this->assertSame(404, self::request($jar, 'GET', 'items/scan_photo/' . $photo)[0]);
        $this->assertSame(404, self::request($jar, 'POST', 'items/scan_photo_remove/' . $photo, [], true, $csrf)[0], 'once');
        $this->assertSame(1, (int) self::$db->query("SELECT COUNT(*) FROM rpos_activity WHERE action = 'item.scan_photo_removed'")->fetchColumn());
    }

    public function test_a_cashier_without_the_items_permission_is_refused(): void
    {
        [$owner, $owner_csrf] = self::sign_in('manager', 'manager-password');
        self::request($owner, 'POST', 'items/scan_photo_add/' . self::$item, ['kind' => 'box_back', 'photo' => self::photo(300, 300)], true, $owner_csrf);
        $photo = (int) self::$db->query("SELECT MAX(photo_id) FROM rpos_item_scan_photos WHERE deleted = 0")->fetchColumn();
        $this->assertGreaterThan(0, $photo);
        $before = count(self::rows());

        [$jar, $csrf] = self::sign_in('carla', 'cashier-password');
        $this->assertSame(403, self::request($jar, 'GET', 'items/scan_photos/' . self::$item, [], true)[0]);
        $this->assertSame(403, self::request($jar, 'GET', 'items/scan_photo/' . $photo)[0]);
        $this->assertSame(403, self::request($jar, 'POST', 'items/scan_photo_add/' . self::$item, ['kind' => 'box_front', 'photo' => self::photo(300, 300)], true, $csrf)[0]);
        $this->assertSame(403, self::request($jar, 'POST', 'items/scan_photo_remove/' . $photo, [], true, $csrf)[0]);
        $this->assertCount($before, self::rows());
        $this->assertSame(0, (int) self::$db->query("SELECT deleted FROM rpos_item_scan_photos WHERE photo_id = $photo")->fetchColumn());
    }
}

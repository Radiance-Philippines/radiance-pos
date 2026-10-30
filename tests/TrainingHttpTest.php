<?php
use PHPUnit\Framework\TestCase;

/*
 * The free training through the web server (#104, modules/training): the shop's admin finds it on Home, in Office and
 * in the setup check, asks for it, sees it waiting, then scheduled once Radiance answers (the admin's file), and may
 * take back a request that still waits; one open request at a time; a cashier has none of it. A new shop on the built-in
 * server (dev/router.php); its requests land in this home's run/training, as on the host.
 */
require_once __DIR__ . '/../tools/new-shop.php';

final class TrainingHttpTest extends TestCase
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
        self::$slug = 'rpos-training-test-' . bin2hex(random_bytes(3));
        self::$dir = dirname(__DIR__) . '/dev/tenants/' . self::$slug;
        mkdir(self::$dir, 0700, true);
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::$port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        file_put_contents(self::$dir . '/.env', 'BASE_URL=http://127.0.0.1:' . self::$port . '/' . self::$slug . "/\nENV=local\nDB_DRIVER=sqlite\n");
        rpos_new_shop_build(self::$dir . '/pos.sqlite', ['company' => 'Training Test', 'address' => 'Lipa City', 'phone' => '0917 123 4567', 'email' => '', 'location' => '',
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
        foreach ([self::$dir, self::training()] as $dir) {
            if ($dir !== '' && is_dir($dir)) {
                $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
                foreach ($it as $f) {
                    $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
                }
                rmdir($dir);
            }
        }
        foreach (glob(sys_get_temp_dir() . '/rpos-training-jar-*') ?: [] as $jar) {
            @unlink($jar);
        }
    }

    protected function setUp(): void
    {
        if (self::$server === null) {
            $this->markTestSkipped('needs proc_open and curl');
        }
    }

    /** The shop's run/training folder in this checkout's dev/ home */
    private static function training(): string
    {
        return self::$slug === '' ? '' : dirname(__DIR__) . '/dev/run/training/' . self::$slug;
    }

    /** @return array{0: int, 1: array<string, string>, 2: string} */
    private static function request(string $jar, string $method, string $path, string $post = ''): array
    {
        $ch = curl_init('http://127.0.0.1:' . self::$port . '/' . self::$slug . '/' . $path);
        $got = [];
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_COOKIEJAR => $jar,
            CURLOPT_COOKIEFILE => $jar,
            CURLOPT_TIMEOUT => 20,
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
        $jar = sys_get_temp_dir() . '/rpos-training-jar-' . bin2hex(random_bytes(4));
        [, , $page] = self::request($jar, 'GET', 'login');
        preg_match('/name="csrf_token" value="([0-9a-f]+)"/', $page, $m);
        [$status] = self::request($jar, 'POST', 'login/submit', http_build_query(['username' => $username, 'password' => $password, 'csrf_token' => $m[1] ?? '']));
        TestCase::assertSame(302, $status, 'signed in as ' . $username);
        [, , $page] = self::request($jar, 'GET', 'home');
        preg_match('/<meta name="csrf-token" content="([0-9a-f]+)"/', $page, $m);

        return [$jar, $m[1] ?? ''];
    }

    private static function form(string $csrf, array $over = []): string
    {
        $tomorrow = (new DateTimeImmutable('tomorrow', new DateTimeZone('Asia/Manila')))->format('Y-m-d');

        return http_build_query($over + [
            'csrf_token' => $csrf,
            'dates' => [['date' => $tomorrow, 'time' => 'afternoon'], ['date' => '', 'time' => 'any'], ['date' => '', 'time' => 'any']],
            'location_id' => '1',
            'address' => 'Lipa City',
            'participants' => '4',
            'tracks' => ['cashier', 'inventory'],
            'contact_name' => 'Ana Reyes',
            'contact_phone' => '0917 123 4567',
            'notes' => '',
        ]);
    }

    public function test_the_admin_asks_sees_it_answered_and_takes_one_back(): void
    {
        [$jar, $csrf] = self::sign_in('manager', 'manager-password');
        // the way in: Home's offer, the Office tile
        [, , $home] = self::request($jar, 'GET', 'home');
        $this->assertStringContainsString('data-rpos-training-offer="none"', $home);
        $this->assertStringContainsString('Free training for your team', $home);
        [, , $office] = self::request($jar, 'GET', 'office');
        $this->assertStringContainsString('/training"', $office);
        $this->assertStringContainsString('rpos-module-tile-training', $office);

        // the form, filled from the shop's settings and the person
        [$status, , $page] = self::request($jar, 'GET', 'training');
        $this->assertSame(200, $status);
        $this->assertStringContainsString('id="training_form"', $page);
        $this->assertMatchesRegularExpression('/name="contact_phone"[^>]*value="0917 123 4567"/', $page);
        $this->assertMatchesRegularExpression('/<textarea[^>]*name="address"[^>]*>\s*Lipa City<\/textarea>/', $page);
        $this->assertStringContainsString('min="' . (new DateTimeImmutable('tomorrow', new DateTimeZone('Asia/Manila')))->format('Y-m-d') . '"', $page);

        // refused: what to fix, what was typed kept
        [$status, , $page] = self::request($jar, 'POST', 'training/request', self::form($csrf, ['participants' => '0', 'contact_phone' => 'ewrwerew', 'notes' => 'keep me']));
        $this->assertSame(422, $status);
        $this->assertStringContainsString('From 1 to 50 participants.', $page);
        $this->assertStringContainsString('Type a Philippine number', $page);
        $this->assertMatchesRegularExpression('/<textarea[^>]*name="notes"[^>]*>\s*keep me<\/textarea>/', $page);
        $this->assertSame([], glob(self::training() . '/*.json') ?: [], 'nothing kept');
        // without the session's token: nothing
        [$status] = self::request($jar, 'POST', 'training/request', self::form('nope'));
        $this->assertSame(403, $status);

        // asked
        [$status, $headers] = self::request($jar, 'POST', 'training/request', self::form($csrf));
        $this->assertSame(302, $status);
        $this->assertStringEndsWith('/training?sent=1', $headers['location'] ?? '');
        $files = glob(self::training() . '/*.json') ?: [];
        $this->assertCount(1, $files);
        $id = basename($files[0], '.json');
        $kept = json_decode((string) file_get_contents($files[0]), true);
        $this->assertSame([self::$slug, 'Training Test', 'stock', 4, ['cashier', 'inventory']], [$kept['slug'], $kept['company'], $kept['branch'], $kept['participants'], $kept['tracks']]);
        [, , $page] = self::request($jar, 'GET', 'training?sent=1');
        $this->assertStringContainsString('data-rpos-training-sent', $page);
        $this->assertStringContainsString('data-rpos-training-open="' . $id . '"', $page);
        $this->assertStringContainsString('Waiting for Radiance', $page);
        $this->assertStringNotContainsString('id="training_form"', $page, 'one open request: no form');
        [, , $home] = self::request($jar, 'GET', 'home');
        $this->assertStringContainsString('data-rpos-training-offer="new"', $home);
        [$status] = self::request($jar, 'POST', 'training/request', self::form($csrf));
        $this->assertSame(409, $status, 'a second one while it waits');
        $this->assertCount(1, glob(self::training() . '/*.json') ?: []);

        // Radiance schedules it (the admin's file): shown, and no longer taken back here
        file_put_contents(self::training() . '/' . $id . '.status.json', json_encode(['status' => 'scheduled', 'at' => (new DateTimeImmutable('tomorrow', new DateTimeZone('Asia/Manila')))->format('Y-m-d') . ' 14:00', 'note' => 'Bring the receipt printer.']));
        [, , $page] = self::request($jar, 'GET', 'training');
        $this->assertStringContainsString('Scheduled', $page);
        $this->assertStringContainsString('02:00 PM', $page);
        $this->assertStringContainsString('From Radiance: Bring the receipt printer.', $page);
        $this->assertStringNotContainsString('training/cancel/', $page);
        [$status] = self::request($jar, 'POST', 'training/cancel/' . $id, http_build_query(['csrf_token' => $csrf]));
        $this->assertSame(409, $status);
        [, , $home] = self::request($jar, 'GET', 'home');
        $this->assertStringContainsString('data-rpos-training-offer="scheduled"', $home);

        // done: the form again, the request among the earlier ones, Home's offer gone
        file_put_contents(self::training() . '/' . $id . '.status.json', json_encode(['status' => 'done', 'at' => (new DateTimeImmutable('tomorrow', new DateTimeZone('Asia/Manila')))->format('Y-m-d') . ' 14:00']));
        [, , $page] = self::request($jar, 'GET', 'training');
        $this->assertStringContainsString('id="training_form"', $page);
        $this->assertStringContainsString('Earlier requests', $page);
        [, , $home] = self::request($jar, 'GET', 'home');
        $this->assertStringNotContainsString('data-rpos-training-offer', $home);

        // a new one, taken back while it waits (the file that came with it: two requests in the same second sort by
        // their random part, so the newest is not always the largest name)
        $requests = static fn (): array => array_filter(glob(self::training() . '/*.json') ?: [], static fn (string $f): bool => !str_ends_with($f, '.status.json'));
        $before = $requests();
        self::request($jar, 'POST', 'training/request', self::form($csrf));
        $new = array_values(array_diff($requests(), $before));
        $this->assertCount(1, $new, 'one new request');
        $second = basename($new[0], '.json');
        $this->assertNotSame($id, $second);
        [$status, $headers] = self::request($jar, 'POST', 'training/cancel/' . $second, http_build_query(['csrf_token' => $csrf]));
        $this->assertSame(302, $status);
        $this->assertStringEndsWith('/training?cancelled=1', $headers['location'] ?? '');
        $this->assertNotNull(json_decode((string) file_get_contents(self::training() . '/' . $second . '.json'), true)['cancelled_at']);
        [$status] = self::request($jar, 'POST', 'training/cancel/..%2F..%2Fpos', http_build_query(['csrf_token' => $csrf]));
        $this->assertSame(409, $status);

        // the activity log has both
        $db = new PDO('sqlite:' . self::$dir . '/pos.sqlite');
        $this->assertSame(['shop.training_requested', 'shop.training_requested', 'shop.training_cancelled'], $db->query("SELECT action FROM rpos_activity WHERE action LIKE 'shop.training%' ORDER BY activity_id")->fetchAll(PDO::FETCH_COLUMN));
    }

    public function test_a_cashier_has_none_of_it(): void
    {
        [$jar, $csrf] = self::sign_in('carla', 'cashier-password');
        [$status, , $page] = self::request($jar, 'GET', 'training');
        $this->assertSame(403, $status);
        $this->assertStringContainsString('Only the shop&#039;s admin', $page);
        $this->assertSame(403, self::request($jar, 'POST', 'training/request', self::form($csrf))[0]);
        [, , $home] = self::request($jar, 'GET', 'home');
        $this->assertStringNotContainsString('data-rpos-training-offer', $home);
    }
}

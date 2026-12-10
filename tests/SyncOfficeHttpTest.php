<?php
use PHPUnit\Framework\TestCase;

/*
 * Office on a paired device (#273; modules/sync/lib/Sync_office): Office > Devices, Phones, Timesheet and Training read
 * and acted on through the sync, signed by the device and by a person signed in online on it. A cashier without the
 * pages' grants is refused every page; the owner lists the devices (no key in the answer), makes a pairing code, sees the
 * people's phones, approves one (never their own), turns one down, unlinks one; the Time clock off refuses the
 * timesheet, on it answers and a punch is voided and a missed one added; a training request is checked, kept, refused
 * while one is open, and cancelled. Every action writes the web's own activity line by that person. Last, the device is
 * unpaired from itself: its next request is refused. Employees ("Online, like Office"): the owner adds one with a job
 * (one of the jobs exactly), changes their information but never their grants (core/Support::SYSTEM_ONLY), and deletes
 * one, never themselves nor Radiance support's own.
 */
require_once __DIR__ . '/../tools/new-shop.php';
require_once __DIR__ . '/../modules/devices/lib/Device_list.php';

final class SyncOfficeHttpTest extends TestCase
{
    private static ?array $server = null;
    private static string $slug = '';
    private static string $dir = '';
    private static int $port = 0;
    private static string $repo = '';

    public static function setUpBeforeClass(): void
    {
        if (!function_exists('proc_open') || !function_exists('curl_init')) {
            return;
        }
        self::$repo = dirname(__DIR__);
        self::$slug = 'rpos-office-test-' . bin2hex(random_bytes(3));
        self::$dir = self::$repo . '/dev/tenants/' . self::$slug;
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::$port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        self::cli(['make-shop', self::$slug, (string) self::$port]);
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
        if (self::$slug === '') {
            return;
        }
        // the shop and what it wrote in this checkout's dev/ home (run/training/<slug>, the push queue)
        foreach (array_merge([self::$dir], glob(self::$repo . '/dev/run/*/' . self::$slug) ?: []) as $dir) {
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
        foreach (glob(sys_get_temp_dir() . '/rpos-office-jar-*') ?: [] as $jar) {
            @unlink($jar);
        }
    }

    protected function setUp(): void
    {
        if (self::$server === null) {
            $this->markTestSkipped('needs proc_open and curl');
        }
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

    private static function pdo(): PDO
    {
        return new PDO('sqlite:' . self::$dir . '/pos.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    }

    /** A request signed as the device signs it: [status, JSON answer or raw body] */
    private static function signed(\OpenSSLAsymmetricKey $key, int $device_id, string $method, string $path, ?array $json = null, string $person = ''): array
    {
        $body = $json === null ? '' : json_encode($json, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $uri = '/' . self::$slug . '/' . $path;
        // the same request signed twice for the same second is a replay (core/Sync/Devices: the signature is kept
        // SIG_KEEP seconds): a request sent again goes a second further back than any time it was signed for, never
        // the same, however the clock ticks between them (within Devices::SKEW)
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

    /** @return list<array<string, mixed>> the activity lines with this action, newest first */
    private static function logged(string $action): array
    {
        $q = self::pdo()->prepare('SELECT person_id, what_table, what_id, summary FROM rpos_activity WHERE action = ? ORDER BY activity_id DESC');
        $q->execute([$action]);

        return $q->fetchAll();
    }

    /**
     * A punch as the time clock writes it (TimeClock::punch): in its chain, hashed by the clock's own private functions, so
     * TimeClock::broken() finds the chain whole
     */
    private static function chained_punch(int $person_id, string $kind, string $at): int
    {
        $pdo = self::pdo();
        $prev = (string) ($pdo->query('SELECT hash FROM rpos_punches ORDER BY punch_id DESC LIMIT 1')->fetchColumn() ?: str_repeat('0', 64));
        [$lat, $lng, $accuracy, $distance, $window] = [13.9411, 121.1631, 12.0, 8, (int) floor(time() / 30)];
        $fields = (new ReflectionMethod(\Radiance\TimeClock::class, 'punch_fields'))->invoke(null, $person_id, 1, $kind, $at, 0, $lat, $lng, $accuracy, $distance, $window, 'location');
        $hash = (new ReflectionMethod(\Radiance\TimeClock::class, 'hash'))->invoke(null, $prev, $fields);
        $pdo->prepare('INSERT INTO rpos_punches (person_id, location_id, kind, at, phone_id, lat, lng, accuracy, distance, "window", prev_hash, hash, proof) VALUES (?, 1, ?, ?, 0, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$person_id, $kind, $at, $lat, $lng, $accuracy, $distance, $window, $prev, $hash, 'location']);

        return (int) $pdo->lastInsertId();
    }

    /** The owner signed in on the web (the timesheet page): a cookie jar */
    private static function web_owner(): string
    {
        $jar = sys_get_temp_dir() . '/rpos-office-jar-' . bin2hex(random_bytes(4));
        $get = static function (string $path, ?array $post = null) use ($jar): string {
            $ch = curl_init('http://127.0.0.1:' . self::$port . '/' . self::$slug . '/' . $path);
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar] + ($post !== null ? [CURLOPT_POSTFIELDS => http_build_query($post)] : []));

            return (string) curl_exec($ch);
        };
        preg_match('/name="csrf_token" value="([0-9a-f]+)"/', $get('login'), $m);
        $get('login/submit', ['username' => 'manager', 'password' => 'manager-password', 'csrf_token' => $m[1] ?? '']);

        return $jar;
    }

    private static function web_page(string $jar, string $path): string
    {
        $ch = curl_init('http://127.0.0.1:' . self::$port . '/' . self::$slug . '/' . $path);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar]);

        return (string) curl_exec($ch);
    }

    private static function phone(int $person_id, string $model, int $waiting): int
    {
        $pdo = self::pdo();
        $pdo->prepare('INSERT INTO rpos_phones (person_id, public_key, model, linked_at, waiting) VALUES (?, ?, ?, ?, ?)')
            ->execute([$person_id, 'test-key-' . bin2hex(random_bytes(6)), $model, date('Y-m-d H:i:s'), $waiting]);

        return (int) $pdo->lastInsertId();
    }

    public function test_the_owner_runs_office_from_a_paired_device(): void
    {
        $code = self::cli(['pair-code', self::$slug])['code'];
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $public = preg_replace('/-----[^-]+-----|\s/', '', openssl_pkey_get_details($key)['key']);
        [$status, $r] = self::signed($key, 0, 'POST', 'sync/pair', ['code' => $code, 'public_key' => $public, 'key_store' => 'tpm', 'name' => 'OWNER-TAB', 'platform' => 'android', 'app_version' => '0.1.0', 'schema' => 41]);
        $this->assertSame(200, $status, json_encode($r));
        $device = (int) $r['device_id'];
        $people = [];
        foreach (['manager' => 'manager-password', 'carla' => 'cashier-password'] as $username => $password) {
            [$status, $r] = self::signed($key, $device, 'POST', 'sync/signin', ['username' => $username, 'password' => $password]);
            $this->assertSame(200, $status, json_encode($r));
            $people[$username] = $r['person_id'] . '.' . $r['person_token'];
        }
        $owner = $people['manager'];
        $get = fn (string $path, string $person = '') => self::signed($key, $device, 'GET', 'sync/office/' . $path, null, $person === '' ? $owner : $person);
        $post = fn (string $path, ?array $json = null, string $person = '') => self::signed($key, $device, 'POST', 'sync/office/' . $path, $json ?? [], $person === '' ? $owner : $person);

        // nobody signed in: refused; the cashier: no grant for any page
        [$status, $r] = self::signed($key, $device, 'GET', 'sync/office/devices');
        $this->assertSame([401, 'person'], [$status, $r['error']]);
        foreach (['devices', 'phones', 'timesheet', 'training'] as $page) {
            [$status, $r] = $get($page, $people['carla']);
            $this->assertSame([403, 'grant'], [$status, $r['error']], $page);
            $this->assertNotSame('', $r['message']);
        }
        [$status, $r] = $post('devices/code', null, $people['carla']);
        $this->assertSame([403, 'grant'], [$status, $r['error']], 'an action too');
        // what is not a page or not an action
        foreach ([['GET', 'items'], ['GET', 'devices/code'], ['POST', 'devices'], ['POST', 'phones/1/delete'], ['GET', 'training/request']] as [$method, $path]) {
            [$status, $r] = $method === 'GET' ? $get($path) : $post($path);
            $this->assertSame([404, 'unknown'], [$status, $r['error']], $method . ' ' . $path);
        }

        // Devices: the list as the page shows it, never a key
        [$status, $r] = $get('devices');
        $this->assertSame(200, $status, json_encode($r));
        $this->assertSame(10, $r['link_minutes']);
        $this->assertCount(1, $r['devices']);
        $this->assertSame([$device, 'OWNER-TAB', 'android', 'tpm', 2, false], [$r['devices'][0]['device_id'], $r['devices'][0]['name'], $r['devices'][0]['platform'], $r['devices'][0]['key_store'], $r['devices'][0]['paired_by'], $r['devices'][0]['stale']]);
        $this->assertSame(Device_list::SHARED, array_keys($r['devices'][0]));
        $this->assertStringNotContainsString($public, json_encode($r));
        $this->assertStringNotContainsStringIgnoringCase('public_key', json_encode($r));
        // a pairing code, logged by the owner
        [$status, $r] = $post('devices/code');
        $this->assertSame(200, $status, json_encode($r));
        $this->assertMatchesRegularExpression('/^[0-9A-HJKMNP-TV-Z]{4}-[0-9A-HJKMNP-TV-Z]{4}-[0-9A-HJKMNP-TV-Z]{4}$/', $r['code']);
        $this->assertSame(10, $r['minutes']);
        $this->assertSame(2, (int) self::logged('device.code_made')[0]['person_id']);

        // Phones: the people, the asker; one's own phone is never approved by oneself
        [$status, $r] = $get('phones');
        $this->assertSame(200, $status, json_encode($r));
        $this->assertSame(2, $r['me']);
        $this->assertEqualsCanonicalizing([2, 3], array_column($r['people'], 'person_id'));
        $own = self::phone(2, 'Owner Phone', 1);
        $carla = self::phone(3, 'Pixel 8', 1);
        [$status, $r] = $post('phones/' . $own . '/approve');
        $this->assertSame([403, 'own_phone'], [$status, $r['error']]);
        [$status, $r] = $post('phones/' . $carla . '/approve');
        $this->assertSame(200, $status, json_encode($r));
        $this->assertSame(0, (int) self::pdo()->query('SELECT waiting FROM rpos_phones WHERE phone_id = ' . $carla)->fetchColumn());
        $this->assertSame(['person_id' => 2, 'what_table' => 'rpos_phones', 'what_id' => (string) $carla, 'summary' => 'Carla Cruz · Pixel 8'], self::logged('phone.approved')[0]);
        $json = json_encode($r);
        $this->assertStringNotContainsString('test-key-', $json, 'no phone key in an answer');
        $this->assertStringNotContainsString('push_token', $json);
        [$status, $r] = $post('phones/' . $carla . '/approve');
        $this->assertSame([404, 'not_found'], [$status, $r['error']], 'approved already: not waiting');
        [$status, $r] = $post('phones/' . $carla . '/reject');
        $this->assertSame([404, 'not_found'], [$status, $r['error']], 'only a waiting phone is turned down');
        $newer = self::phone(3, 'Galaxy A15', 1);
        [$status] = $post('phones/' . $newer . '/reject');
        $this->assertSame(200, $status);
        $this->assertNotNull(self::pdo()->query('SELECT revoked_at FROM rpos_phones WHERE phone_id = ' . $newer)->fetchColumn());
        $this->assertSame(2, (int) self::logged('phone.rejected')[0]['person_id']);
        [$status] = $post('phones/' . $carla . '/unlink');
        $this->assertSame(200, $status);
        $this->assertNotNull(self::pdo()->query('SELECT revoked_at FROM rpos_phones WHERE phone_id = ' . $carla)->fetchColumn());
        $this->assertSame('Carla Cruz · Pixel 8', self::logged('phone.unlinked')[0]['summary']);
        [$status, $r] = $post('phones/999999/unlink');
        $this->assertSame([404, 'not_found'], [$status, $r['error']]);

        // Timesheet: the Time clock off, then on
        [$status, $r] = $get('timesheet');
        $this->assertSame([409, 'clock_off'], [$status, $r['error']]);
        [$status, $r] = $post('punches/add', ['person_id' => 3]);
        $this->assertSame([409, 'clock_off'], [$status, $r['error']]);
        self::pdo()->exec("INSERT INTO app_config (key, value) VALUES ('rpos_time_clock', '1') ON CONFLICT (key) DO UPDATE SET value = excluded.value");
        $today = (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->format('Y-m-d');
        // Carla timed in and out at the branch, as the clock writes punches (in its chain)
        $punch = self::chained_punch(3, 'in', $today . ' 00:01:00');
        self::chained_punch(3, 'out', $today . ' 00:04:00');
        [$status, $r] = $get('timesheet?from=' . $today . '&to=' . $today . '&location=1');
        $this->assertSame(200, $status, json_encode($r));
        $this->assertSame([$today, $today, 1], [$r['from'], $r['to'], $r['location']]);
        foreach (['branches', 'people', 'sheet', 'refusals', 'broken'] as $field) {
            $this->assertArrayHasKey($field, $r);
        }
        $this->assertSame(1, $r['branches'][0]['location_id']);
        $this->assertContains(3, array_column($r['people'], 'person_id'));
        $this->assertNull($r['broken'], 'the punches as the clock wrote them: the chain whole');
        [$status, $r] = $post('punches/' . $punch . '/void', ['reason' => '  ']);
        $this->assertSame([422, 'not_fixed'], [$status, $r['error']], 'a fix needs its reason');
        [$status, $r] = $post('punches/' . $punch . '/void', ['reason' => 'Pressed by mistake']);
        $this->assertSame([200, 3], [$status, $r['person_id'] ?? null], json_encode($r));
        $this->assertSame([2, 'rpos_punches', (string) $punch], [(int) self::logged('clock.fix')[0]['person_id'], self::logged('clock.fix')[0]['what_table'], self::logged('clock.fix')[0]['what_id']]);
        [$status, $r] = $post('punches/' . $punch . '/void', ['reason' => 'Again']);
        $this->assertSame([422, 'not_fixed'], [$status, $r['error']], 'voided once');
        [$status, $r] = $post('punches/add', ['person_id' => 3, 'location_id' => 1, 'kind' => 'in', 'date' => $today, 'time' => '00:02', 'reason' => 'Phone was dead']);
        $this->assertSame([200, 3], [$status, $r['person_id'] ?? null], json_encode($r));
        $this->assertStringContainsString('Carla Cruz · + in ' . $today . ' 00:02 · Phone was dead', self::logged('clock.fix')[0]['summary']);
        [$status, $r] = $post('punches/add', ['person_id' => 3, 'location_id' => 1, 'kind' => 'in', 'date' => '2099-01-01', 'time' => '08:00', 'reason' => 'Ahead']);
        $this->assertSame([422, 'not_fixed'], [$status, $r['error']], 'never ahead of now');
        [$status, $r] = $post('punches/add', ['person_id' => 3, 'location_id' => 99, 'kind' => 'in', 'date' => $today, 'time' => '00:03', 'reason' => 'No such branch']);
        $this->assertSame([422, 'not_fixed'], [$status, $r['error']]);
        // a punch voided and one added from the device: their fixes are in the fixes' own chain, as the web's are, so
        // neither the device nor the web's Timesheet says a punch was changed outside the POS
        [$status, $r] = $get('timesheet?from=' . $today . '&to=' . $today);
        $this->assertSame(200, $status);
        $this->assertNull($r['broken'], json_encode($r['broken']));
        $this->assertSame(2, (int) self::pdo()->query('SELECT COUNT(*) FROM rpos_punch_fixes')->fetchColumn());
        $web = self::web_page(self::web_owner(), 'timesheet?from=' . $today . '&to=' . $today);
        $this->assertStringContainsString('Carla Cruz', $web, 'the web\'s Timesheet');
        $this->assertStringNotContainsString('data-rpos-timesheet-broken', $web);

        // Training: nothing open; checked, kept, one at a time, cancelled
        [$status, $r] = $get('training');
        $this->assertSame(200, $status, json_encode($r));
        $this->assertSame([null, [], 90], [$r['open'], $r['earlier'], $r['ahead_days']]);
        $this->assertSame(1, $r['branches'][0]['location_id']);
        $tomorrow = (new DateTimeImmutable('tomorrow', new DateTimeZone('Asia/Manila')))->format('Y-m-d');
        $form = [
            'dates' => [['date' => $tomorrow, 'time' => 'afternoon'], ['date' => '', 'time' => 'any'], ['date' => '', 'time' => 'any']],
            'location_id' => 1, 'address' => 'Lipa City', 'participants' => 4, 'tracks' => ['cashier', 'inventory'],
            'contact_name' => 'Ana Reyes', 'contact_phone' => '0917 123 4567', 'notes' => '',
        ];
        // numbers as JSON numbers (the app's) or as text (the web form's) alike
        [$status, $r] = $post('training/request', ['participants' => '0'] + $form);
        $this->assertSame([422, 'invalid'], [$status, $r['error']]);
        $this->assertSame('From 1 to 50 participants.', $r['errors']['participants'] ?? null);
        [$status, $r] = $post('training/request', $form);
        $this->assertSame(200, $status, json_encode($r));
        $id = (string) $r['request']['id'];
        $this->assertSame([4, ['cashier', 'inventory'], 2], [$r['request']['participants'], $r['request']['tracks'], $r['request']['requested_by']['person_id'] ?? null]);
        $this->assertSame([2, $id], [(int) self::logged('shop.training_requested')[0]['person_id'], self::logged('shop.training_requested')[0]['what_id']]);
        [$status, $r] = $post('training/request', $form);
        $this->assertSame([409, 'training_open'], [$status, $r['error']]);
        [$status, $r] = $get('training');
        $this->assertSame($id, $r['open']['id'] ?? null);
        [$status, $r] = $post('training/' . $id . '/cancel');
        $this->assertSame(200, $status, json_encode($r));
        $this->assertSame([2, $id], [(int) self::logged('shop.training_cancelled')[0]['person_id'], self::logged('shop.training_cancelled')[0]['what_id']]);
        [$status, $r] = $post('training/' . $id . '/cancel');
        $this->assertSame([409, 'not_cancelled'], [$status, $r['error']]);
        [, $r] = $get('training');
        $this->assertNull($r['open']);

        // a shop whose subscription is off takes nothing
        self::pdo()->exec("INSERT INTO app_config (key, value) VALUES ('application_status', '0') ON CONFLICT (key) DO UPDATE SET value = excluded.value");
        [$status, $r] = $get('devices');
        $this->assertSame([402, 'unpaid'], [$status, $r['error']]);
        self::pdo()->exec("UPDATE app_config SET value = '1' WHERE key = 'application_status'");

        // the device unpaired from itself: logged, and its next request refused
        [$status, $r] = $post('devices/' . $device . '/unpair');
        $this->assertSame(200, $status, json_encode($r));
        $this->assertNotNull($r['devices'][0]['revoked_at']);
        $this->assertSame(['person_id' => 2, 'what_table' => 'rpos_devices', 'what_id' => (string) $device, 'summary' => 'OWNER-TAB'], self::logged('device.revoked')[0]);
        [$status, $r] = $get('devices');
        $this->assertSame([401, 'revoked'], [$status, $r['error']]);
    }

    /** A device paired anew, the owner and the cashier signed in on it: [key, device id, owner's header, cashier's] */
    private function paired(string $name): array
    {
        $code = self::cli(['pair-code', self::$slug])['code'];
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $public = preg_replace('/-----[^-]+-----|\s/', '', openssl_pkey_get_details($key)['key']);
        [$status, $r] = self::signed($key, 0, 'POST', 'sync/pair', ['code' => $code, 'public_key' => $public, 'key_store' => 'tpm', 'name' => $name, 'platform' => 'android', 'app_version' => '0.1.0', 'schema' => 41]);
        $this->assertSame(200, $status, json_encode($r));
        $device = (int) $r['device_id'];
        $people = [];
        foreach (['manager' => 'manager-password', 'carla' => 'cashier-password'] as $username => $password) {
            [$status, $r] = self::signed($key, $device, 'POST', 'sync/signin', ['username' => $username, 'password' => $password]);
            $this->assertSame(200, $status, json_encode($r));
            $people[$username] = $r['person_id'] . '.' . $r['person_token'];
        }

        return [$key, $device, $people['manager'], $people['carla']];
    }

    /** A sale as the web saves one (the sale and one line of item 1), for the email test */
    private static function sale_row(int $id, int $by, int $status, int $type, ?int $customer, array $extra = []): void
    {
        $pdo = self::pdo();
        $row = $extra + ['sale_id' => $id, 'sale_time' => date('Y-m-d') . ' 09:00:00', 'customer_id' => $customer, 'employee_id' => $by, 'comment' => '',
            'invoice_number' => null, 'quote_number' => null, 'work_order_number' => null, 'sale_status' => $status, 'sale_type' => $type];
        $pdo->prepare('INSERT INTO sales (' . implode(', ', array_keys($row)) . ') VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')')->execute(array_values($row));
        $pdo->prepare('INSERT INTO sales_items (sale_id, item_id, line, description, serialnumber, quantity_purchased, item_cost_price, item_unit_price, discount, discount_type, item_location, print_option) VALUES (?, 1, 1, \'\', \'\', 1000, 400, 650, 0, 0, 1, 0)')->execute([$id]);
    }

    public function test_a_sale_is_emailed_to_its_customer_from_a_paired_device(): void
    {
        [$key, $device, $owner, $carla] = $this->paired('MAIL-TAB');
        $post = fn (string $path, array $json, string $person) => self::signed($key, $device, 'POST', 'sync/office/' . $path, $json, $person);
        $pdo = self::pdo();
        $capture = self::$dir . '/mail-capture';
        $env = (string) file_get_contents(self::$dir . '/.env');
        $set_env = static fn (string $extra) => file_put_contents(self::$dir . '/.env', $env . "\n" . $extra . "\n");
        $person = static fn (int $id, string $first, string $email) => $pdo->prepare("INSERT INTO people (person_id, first_name, last_name, phone_number, email, address_1, address_2, city, state, zip, country, comments) VALUES (?, ?, 'Dela Cruz', '', ?, '', '', '', '', '', '', '')")->execute([$id, $first, $email]);
        $person(20, 'Juan', 'juan@customer.test');
        $person(21, 'Nora', 'nora at nowhere');
        $person(22, 'Ben', '');
        foreach ([20, 21, 22] as $id) {
            $pdo->exec('INSERT INTO customers (person_id, employee_id) VALUES (' . $id . ', 2)');
        }
        // 101 the owner's sale to Juan, 102 Carla's own, 103 the owner's to Nora (a bad address), 104 to Ben (none), 105 to nobody,
        // 106 the owner's hold, 107 a voided one, 108 Carla's quote, 109 the owner's work order (held), 110 the owner's invoice
        self::sale_row(101, 2, 0, 0, 20);
        self::sale_row(102, 3, 0, 0, 20);
        self::sale_row(103, 2, 0, 0, 21);
        self::sale_row(104, 2, 0, 0, 22);
        self::sale_row(105, 2, 0, 0, null);
        self::sale_row(106, 2, 1, 0, 20);
        self::sale_row(107, 2, 2, 0, 20);
        self::sale_row(108, 3, 1, 3, 20, ['quote_number' => 'Q-108']);
        self::sale_row(109, 2, 1, 2, 20, ['work_order_number' => 'W-109']);
        self::sale_row(110, 2, 0, 0, 20, ['invoice_number' => 'INV-110']);

        // the Sales grant: Carla without it is refused
        $pdo->exec("DELETE FROM grants WHERE person_id = 3 AND permission_id IN ('sales', 'sales_stock')");
        [$status, $r] = $post('sales/102/email', ['type' => 'receipt'], $carla);
        $this->assertSame([403, 'grant'], [$status, $r['error']]);
        $pdo->exec("INSERT INTO grants (permission_id, person_id, menu_group) VALUES ('sales', 3, 'home'), ('sales_stock', 3, 'home')");

        // refusals, in the web's own order and words
        [$status, $r] = $post('sales/101/email', ['type' => 'pdf'], $owner);
        $this->assertSame([422, 'type'], [$status, $r['error']]);
        [$status, $r] = $post('sales/101/email', [], $owner);
        $this->assertSame([422, 'type'], [$status, $r['error']]);
        [$status, $r] = $post('sales/999/email', ['type' => 'receipt'], $owner);
        $this->assertSame([404, 'not_found'], [$status, $r['error']], 'no such sale on the server');
        [$status, $r] = $post('sales/101/email', ['type' => 'receipt'], $carla);
        $this->assertSame([404, 'not_found'], [$status, $r['error']], "another's sale: not found for a cashier with own sales only (#425)");
        [$status, $r] = $post('sales/109/email', ['type' => 'work_order'], $carla);
        $this->assertSame([404, 'not_found'], [$status, $r['error']], "the owner's work order: the own-sales rule first, as the web");
        $this->assertSame([], self::logged('sale.refused'), 'a not-found is not a held-sale refusal');
        // her own hold is hers, and another cashier's hold is refused where the own-sales rule lets her see the sale
        $pdo->exec("INSERT INTO grants (permission_id, person_id, menu_group) VALUES ('reports_sales', 3, '--'), ('reports_sales_all', 3, '--')");
        [$status, $r] = $post('sales/106/email', ['type' => 'receipt'], $carla);
        $this->assertSame([409, 'held'], [$status, $r['error']], "another cashier's hold (#219)");
        $this->assertNotSame('', $r['message']);
        $this->assertSame('POS 106 · held by another cashier · email', self::logged('sale.refused')[0]['summary']);
        $pdo->exec("DELETE FROM grants WHERE person_id = 3 AND permission_id IN ('reports_sales', 'reports_sales_all')");
        [$status, $r] = $post('sales/107/email', ['type' => 'receipt'], $owner);
        $this->assertSame([409, 'voided'], [$status, $r['error']], 'a voided sale (#97)');
        $this->assertSame([], glob($capture . '/*.eml') ?: [], 'nothing refused sent anything');
        // the customer has no address that works: none, a bad one, no customer at all
        foreach ([103, 104, 105] as $sale) {
            [$status, $r] = $post('sales/' . $sale . '/email', ['type' => 'receipt'], $owner);
            $this->assertSame([422, 'no_email'], [$status, $r['error']], 'POS ' . $sale);
        }
        [$status, $r] = $post('sales/104/email', ['type' => 'invoice'], $owner);
        $this->assertSame([422, 'no_email'], [$status, $r['error']]);

        // the shop has no email set up (no sender): refused, before anything is sent
        [$status, $r] = $post('sales/101/email', ['type' => 'receipt'], $owner);
        $this->assertSame([409, 'mail_not_set_up'], [$status, $r['error']]);
        $this->assertSame([], self::logged('sale.emailed'));

        // set up, but the mail cannot be written: the send itself failed
        $pdo->exec("INSERT INTO app_config (key, value) VALUES ('email', 'shop@test.example') ON CONFLICT (key) DO UPDATE SET value = excluded.value");
        file_put_contents(self::$dir . '/not-a-folder', 'x');
        $set_env('RPOS_MAIL_CAPTURE=' . self::$dir . '/not-a-folder/mail');
        [$status, $r] = $post('sales/101/email', ['type' => 'receipt'], $owner);
        $this->assertSame([502, 'unsent'], [$status, $r['error']]);
        $this->assertSame([], self::logged('sale.emailed'), 'an unsent one is not logged as sent');

        // sent: the owner's receipt, Carla's own, her quote, the owner's work order and invoice
        $set_env('RPOS_MAIL_CAPTURE=' . $capture);
        foreach ([[$owner, 101, 'receipt', 2], [$carla, 102, 'receipt', 3], [$carla, 108, 'quote', 3], [$owner, 109, 'work_order', 2], [$owner, 110, 'invoice', 2]] as [$who, $sale, $type, $by]) {
            [$status, $r] = $post('sales/' . $sale . '/email', ['type' => $type], $who);
            $this->assertSame(200, $status, 'POS ' . $sale . ' ' . json_encode($r));
            $this->assertSame(['ok' => true, 'sent_to' => 'juan@customer.test', 'type' => $type], $r);
            $log = self::logged('sale.emailed')[0];
            $this->assertSame([$by, 'sales', (string) $sale, 'POS ' . $sale . ' · ' . $type . ' · juan@customer.test'], [(int) $log['person_id'], $log['what_table'], $log['what_id'], $log['summary']]);
        }
        $files = glob($capture . '/*.eml') ?: [];
        $this->assertCount(5, $files, 'one mail each');
        $mail = '';
        foreach ($files as $file) {
            $mail .= (string) file_get_contents($file);
        }
        $this->assertSame(5, substr_count($mail, 'To: <juan@customer.test>'));
        // her own hold, and the owner's (who may open anyone's)
        self::sale_row(111, 3, 1, 0, 20);
        [$status] = $post('sales/111/email', ['type' => 'receipt'], $carla);
        $this->assertSame(200, $status, 'her own hold');
        [$status] = $post('sales/106/email', ['type' => 'receipt'], $owner);
        $this->assertSame(200, $status, "the owner may email anyone's hold");
        file_put_contents(self::$dir . '/.env', $env);
    }

    public function test_the_owner_adds_changes_and_deletes_an_employee_from_a_paired_device(): void
    {
        [$key, $device, $owner, $carla] = $this->paired('OWNER-PHONE');
        $get = fn (string $path, string $person) => self::signed($key, $device, 'GET', 'sync/office/' . $path, null, $person);
        $post = fn (string $path, array $json, string $person) => self::signed($key, $device, 'POST', 'sync/office/' . $path, $json, $person);

        [$status, $r] = $get('employees', $carla);
        $this->assertSame([403, 'grant'], [$status, $r['error']], 'a cashier has no Employees');
        [$status, $r] = $get('employees', $owner);
        $this->assertSame(200, $status, json_encode($r));
        $this->assertSame(['cashier', 'inventory', 'manager', 'owner'], array_keys($r['jobs']));
        $this->assertContains('sales', $r['jobs']['cashier']);
        $this->assertSame(1, $r['branches'][0]['location_id']);
        $this->assertSame([2, false], [$r['me'], $r['system']]);

        // added with a job: checked as the web checks, one of the jobs exactly
        $ben = ['first_name' => 'Ben', 'last_name' => 'Ramos', 'email' => '', 'phone_number' => '0917 555 0101', 'username' => 'benramos', 'password' => 'ben-password-1', 'repeat_password' => 'ben-password-1', 'language' => ':', 'branches' => ['1']];
        [$status, $r] = $post('employees', ['first_name' => ''] + $ben + ['job' => 'cashier'], $owner);
        $this->assertSame([422, 'invalid'], [$status, $r['error']]);
        $this->assertSame('Type the first name.', $r['errors']['first_name'] ?? null);
        [$status, $r] = $post('employees', $ben + ['job' => 'custom'], $owner);
        $this->assertSame('Pick one of the jobs. Only Radiance can turn single permissions on or off.', $r['errors']['grants'] ?? null);
        [$status, $r] = $post('employees', $ben + ['job' => 'cashier', 'grants' => ['config', 'employees']], $owner);
        $this->assertSame(200, $status, json_encode($r));
        $id = $r['employee']['person_id'];
        $this->assertSame(['Ben', 'benramos', 0], [$r['employee']['first_name'], $r['employee']['username'], $r['employee']['deleted']]);
        $this->assertArrayNotHasKey('password', $r['employee']);
        $this->assertContains('sales', $r['employee']['grants']);
        $this->assertContains('sales_stock', $r['employee']['grants'], 'the branch picked');
        $this->assertNotContains('config', $r['employee']['grants'], 'a posted switch is not read');
        $grants = $r['employee']['grants'];
        $log = self::logged('employee.saved')[0];
        $this->assertSame([2, (string) $id], [(int) $log['person_id'], $log['what_id']]);
        $this->assertStringContainsString('benramos (new)', $log['summary']);
        $this->assertTrue(password_verify('ben-password-1', (string) self::pdo()->query('SELECT password FROM employees WHERE person_id = ' . $id)->fetchColumn()));

        // changed: what is sent, the rest kept; the grants never
        [$status, $r] = $post('employees/' . $id, ['last_name' => 'Ramos-Lim', 'grants' => ['config'], 'job' => 'owner'], $owner);
        $this->assertSame(200, $status, json_encode($r));
        $this->assertSame(['Ben', 'Ramos-Lim', '0917 555 0101', 'benramos'], [$r['employee']['first_name'], $r['employee']['last_name'], $r['employee']['phone_number'], $r['employee']['username']]);
        $this->assertSame($grants, $r['employee']['grants']);
        $this->assertTrue(password_verify('ben-password-1', (string) self::pdo()->query('SELECT password FROM employees WHERE person_id = ' . $id)->fetchColumn()), 'no password: kept');
        [$status, $r] = $post('employees/' . $id, ['username' => 'manager'], $owner);
        $this->assertSame([422, 'invalid'], [$status, $r['error']]);
        $this->assertArrayHasKey('username', $r['errors']);
        [$status, $r] = $post('employees/1', ['last_name' => 'X'], $owner);
        $this->assertSame([403, 'not_editable'], [$status, $r['error']], 'Radiance support\'s own');
        [$status, $r] = $post('employees/999999', ['last_name' => 'X'], $owner);
        $this->assertSame([404, 'not_found'], [$status, $r['error']]);

        // deleted: never oneself
        [$status, $r] = $post('employees/2/delete', [], $owner);
        $this->assertSame([409, 'not_deleted'], [$status, $r['error']]);
        $this->assertNotSame('', $r['message']);
        [$status] = $post('employees/' . $id . '/delete', [], $owner);
        $this->assertSame(200, $status);
        $this->assertSame(1, (int) self::pdo()->query('SELECT deleted FROM employees WHERE person_id = ' . $id)->fetchColumn());
        $this->assertSame(2, (int) self::logged('employee.deleted')[0]['person_id']);
        [$status, $r] = $post('employees/' . $id . '/delete', [], $owner);
        $this->assertSame([404, 'not_found'], [$status, $r['error']]);
    }

    public function test_refer_and_a_one_time_web_pass_from_the_app(): void
    {
        [$key, $device, $owner, $carla] = $this->paired('CARLA-PHONE');
        $get = fn (string $path, string $person) => self::signed($key, $device, 'GET', 'sync/office/' . $path, null, $person);
        $post = fn (string $path, array $json, string $person) => self::signed($key, $device, 'POST', 'sync/office/' . $path, $json, $person);

        // Refer & earn, the cashier's own: her link made the first time
        [$status, $r] = $get('refer', $carla);
        $this->assertSame(200, $status, json_encode($r));
        $this->assertNotNull($r['code']);
        $this->assertStringContainsString((string) $r['code'], (string) $r['link']);
        $this->assertSame([0, ['name' => '', 'number' => '']], [$r['counted'], $r['gcash']]);
        [$status, $again] = $get('refer', $carla);
        $this->assertSame($r['code'], $again['code'], 'the same link');
        [$status, $r] = $post('refer/gcash', ['gcash_name' => 'Carla Cruz', 'gcash_number' => '12'], $carla);
        $this->assertSame([422, 'invalid'], [$status, $r['error']]);
        $this->assertArrayHasKey('gcash_number', $r['errors']);
        [$status, $r] = $post('refer/gcash', ['gcash_name' => 'Carla Cruz', 'gcash_number' => '0917 123 4567'], $carla);
        $this->assertSame(200, $status, json_encode($r));
        $this->assertSame('Carla Cruz', $r['gcash']['name']);
        $this->assertStringContainsString('…4567', (string) self::pdo()->query("SELECT summary FROM rpos_activity WHERE action = 'person.referral_gcash' ORDER BY activity_id DESC LIMIT 1")->fetchColumn());

        // a page the app doesn't draw: opened in the browser already signed in, once, a page of this shop only
        foreach (['https://evil.example/', '//evil.example', '../other', 'home\\x'] as $bad) {
            [$status, $r] = $post('web-pass', ['page' => $bad], $carla);
            $this->assertSame([422, 'page'], [$status, $r['error']], $bad);
        }
        [$status, $r] = $post('web-pass', ['page' => 'refer'], $carla);
        $this->assertSame(200, $status, json_encode($r));
        $this->assertStringStartsWith('http://127.0.0.1:' . self::$port . '/' . self::$slug . '/login/pass?t=', $r['url']);
        $this->assertEqualsWithDelta(time() + 60, $r['expires_at'], 3);
        $open = static function (string $url, string $jar): array {
            $ch = curl_init($url);
            $location = '';
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_HEADERFUNCTION => function ($ch, $h) use (&$location) {
                if (stripos($h, 'Location:') === 0) {
                    $location = trim(substr($h, 9));
                }

                return strlen($h);
            }]);
            curl_exec($ch);

            return [(int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), $location];
        };
        $jar = sys_get_temp_dir() . '/rpos-office-jar-' . bin2hex(random_bytes(4));
        [$status, $location] = $open($r['url'], $jar);
        $this->assertSame([302, 'http://127.0.0.1:' . self::$port . '/' . self::$slug . '/refer'], [$status, $location], 'signed in, on the page asked for');
        $this->assertStringContainsString('Refer', self::web_page($jar, 'refer'), 'the session is hers');
        $this->assertSame('carla · from the app: CARLA-PHONE', (string) self::pdo()->query("SELECT summary FROM rpos_activity WHERE action = 'auth.sign_in' ORDER BY activity_id DESC LIMIT 1")->fetchColumn());
        // once
        $jar2 = sys_get_temp_dir() . '/rpos-office-jar-' . bin2hex(random_bytes(4));
        [$status, $location] = $open($r['url'], $jar2);
        $this->assertSame([302, 'http://127.0.0.1:' . self::$port . '/' . self::$slug . '/login'], [$status, $location], 'used: the sign-in page');
        $this->assertStringContainsString('That link from the app is used or too old.', self::web_page($jar2, 'login'));
        // too old
        [, $r] = $post('web-pass', ['page' => ''], $carla);
        self::pdo()->exec('UPDATE rpos_web_passes SET expires_at = expires_at - 120 WHERE used_at IS NULL');
        [$status, $location] = $open($r['url'], sys_get_temp_dir() . '/rpos-office-jar-' . bin2hex(random_bytes(4)));
        $this->assertSame([302, 'http://127.0.0.1:' . self::$port . '/' . self::$slug . '/login'], [$status, $location]);
        $this->assertSame(0, (int) self::pdo()->query("SELECT COUNT(*) FROM rpos_web_passes WHERE token_hash LIKE '%" . substr($r['url'], -10) . "%'")->fetchColumn(), 'kept hashed, never the token');
    }
}

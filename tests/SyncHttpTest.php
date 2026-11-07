<?php
use PHPUnit\Framework\TestCase;

/*
 * The sync with the Radiance POS apps through the web server (radiance-pos-apps#6, P2.4 and P2.5; docs/SYNC.md;
 * modules/sync, modules/devices, core/Sync): an owner's pairing code; a device (a key made here, as a PC makes its own)
 * pairs with it, signed; a wrong code, a used one, an old app; the online sign-in (good, wrong, 5 wrong then wait); its
 * copy of the shop (trimmed, secrets gone, a cursor, resumed from a byte); a sale rung on that copy by the server's own
 * engine standing in for the device, pushed: applied once, its ids in the device's block, re-checked ok by the server's
 * engine; the same batch again changes nothing; a broken chain refused with nothing applied; refusals (a table changed
 * online only, an id outside the block); a price changed in the browser pulled (and the device's own entries not sent
 * back); the latest change wins per field; Office > Devices; unpaired: refused from the next request.
 */
require_once __DIR__ . '/../tools/new-shop.php';

final class SyncHttpTest extends TestCase
{
    private static ?array $server = null;
    private static string $slug = '';
    private static string $dir = '';
    private static int $port = 0;
    private static string $repo = '';
    /** @var array<string, mixed> */
    private static array $state = [];

    public static function setUpBeforeClass(): void
    {
        if (!function_exists('proc_open') || !function_exists('curl_init')) {
            return;
        }
        self::$repo = dirname(__DIR__);
        self::$slug = 'rpos-sync-test-' . bin2hex(random_bytes(3));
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
        foreach ([self::$dir, self::$state['device_dir'] ?? ''] as $dir) {
            if ($dir !== '' && is_dir($dir)) {
                $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
                foreach ($it as $f) {
                    $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
                }
                rmdir($dir);
            }
        }
        foreach (glob(sys_get_temp_dir() . '/rpos-sync-jar-*') ?: [] as $jar) {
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

    /** @return array{0: int, 1: array<string, string>, 2: string} */
    private static function request(?string $jar, string $method, string $path, string $body = '', array $headers = []): array
    {
        $ch = curl_init('http://127.0.0.1:' . self::$port . '/' . self::$slug . '/' . $path);
        $got = [];
        $opts = [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_HTTPHEADER => $headers, CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HEADERFUNCTION => function ($ch, $h) use (&$got) {
                $p = strpos($h, ':');
                if ($p !== false) {
                    $got[strtolower(trim(substr($h, 0, $p)))] = trim(substr($h, $p + 1));
                }

                return strlen($h);
            },
        ];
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

    private static function sign_in(string $username, string $password): array
    {
        $jar = sys_get_temp_dir() . '/rpos-sync-jar-' . bin2hex(random_bytes(4));
        [, , $page] = self::request($jar, 'GET', 'login');
        preg_match('/name="csrf_token" value="([0-9a-f]+)"/', $page, $m);
        [$status] = self::request($jar, 'POST', 'login/submit', http_build_query(['username' => $username, 'password' => $password, 'csrf_token' => $m[1] ?? '']));
        TestCase::assertSame(302, $status, 'signed in as ' . $username);
        [, , $page] = self::request($jar, 'GET', 'home');
        preg_match('/<meta name="csrf-token" content="([0-9a-f]+)"/', $page, $m);

        return [$jar, $m[1] ?? ''];
    }

    /** A device's key, as a PC makes one in its TPM: [private key, the public key as base64 DER] */
    private static function key(): array
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);

        return [$key, preg_replace('/-----[^-]+-----|\s/', '', openssl_pkey_get_details($key)['key'])];
    }

    /** A request signed as the device signs it: [status, headers, JSON answer or raw body] */
    private static function signed(\OpenSSLAsymmetricKey $key, int $device_id, string $method, string $path, ?array $json = null, array $headers = [], ?int $time = null): array
    {
        $body = $json === null ? '' : json_encode($json, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $uri = '/' . self::$slug . '/' . $path;
        $time ??= time();
        openssl_sign(strtoupper($method) . "\n" . $uri . "\n" . $time . "\n" . hash('sha256', $body), $sig, $key, OPENSSL_ALGO_SHA256);
        [$status, $got, $out] = self::request(null, $method, $path, $body, array_merge([
            'Content-Type: application/json', 'X-Rpos-Device: ' . $device_id, 'X-Rpos-Time: ' . $time, 'X-Rpos-Sig: ' . base64_encode($sig),
        ], $headers));
        $decoded = json_decode($out, true);

        return [$status, $got, is_array($decoded) ? $decoded : $out];
    }

    private static function pair(\OpenSSLAsymmetricKey $key, string $public, string $code, int $schema = 41, string $name = 'COUNTER-1'): array
    {
        return self::signed($key, 0, 'POST', 'sync/pair', [
            'code' => $code, 'public_key' => $public, 'key_store' => 'tpm', 'name' => $name, 'platform' => 'windows', 'app_version' => '0.1.0', 'schema' => $schema,
        ]);
    }

    /** A device's entries chained after $prev */
    private static function chained(array $ops, string $prev): array
    {
        foreach ($ops as $i => $op) {
            $ops[$i]['hash'] = $prev = \Radiance\Sync\Push::hash($prev, $op);
        }

        return $ops;
    }

    public function test_a_pc_pairs_signs_in_downloads_sells_and_syncs(): void
    {
        // the owner's code
        $code = self::cli(['pair-code', self::$slug])['code'];
        $this->assertMatchesRegularExpression('/^[0-9A-HJKMNP-TV-Z]{4}-[0-9A-HJKMNP-TV-Z]{4}-[0-9A-HJKMNP-TV-Z]{4}$/', $code);
        $this->assertSame('0', (string) self::pdo()->query('SELECT enabled FROM rpos_sync_self')->fetchColumn(), 'no device yet: nothing is logged');
        $this->assertSame(0, (int) self::pdo()->query('SELECT COUNT(*) FROM rpos_sync_log')->fetchColumn());

        [$key, $public] = self::key();
        // refusals before it pairs
        [$status, , $r] = self::pair($key, $public, 'ZZZZ-ZZZZ-ZZZZ');
        $this->assertSame([400, 'code'], [$status, $r['error']], 'a code the shop never made');
        [$status, , $r] = self::pair($key, $public, $code, 40);
        $this->assertSame([426, 'schema'], [$status, $r['error']], 'an app older than the shop');
        [$other] = self::key();
        [$status, , $r] = self::signed($other, 0, 'POST', 'sync/pair', ['code' => $code, 'public_key' => $public, 'key_store' => 'tpm', 'name' => 'X', 'platform' => 'windows', 'app_version' => '0.1.0', 'schema' => 41]);
        $this->assertSame([401, 'signature'], [$status, $r['error']], 'signed by another key than the one it sends');

        // paired: device 1, the shop's sync on
        [$status, , $r] = self::pair($key, $public, strtolower(str_replace('-', '', $code)));
        $this->assertSame(200, $status, json_encode($r));
        $this->assertTrue($r['ok']);
        $device = (int) $r['device_id'];
        $this->assertSame(1, $device);
        $this->assertSame(10000000000, $r['id_base']);
        $this->assertSame('Sync Test Pharmacy', $r['shop']['name']);
        $this->assertSame('1', (string) self::pdo()->query('SELECT enabled FROM rpos_sync_self')->fetchColumn());
        [$status, , $r] = self::pair($key, $public, $code);
        $this->assertSame([409, 'code_used'], [$status, $r['error']], 'a code pairs once');

        // signed requests
        [$status, , $r] = self::signed($key, $device, 'GET', 'sync/hello', null, [], time() - 500);
        $this->assertSame([401, 'clock'], [$status, $r['error']]);
        [$status, , $r] = self::signed($other, $device, 'GET', 'sync/hello');
        $this->assertSame([401, 'signature'], [$status, $r['error']]);
        [$status, , $r] = self::signed($key, $device, 'GET', 'sync/hello');
        $this->assertSame(200, $status);
        $this->assertSame(['device_id' => 1, 'schema' => 41, 'applied_seq' => 0, 'applied_hash' => str_repeat('0', 64), 'cursor' => 0], array_intersect_key($r, array_flip(['device_id', 'schema', 'applied_seq', 'applied_hash', 'cursor'])));

        // the online sign-in
        [$status, , $r] = self::signed($key, $device, 'POST', 'sync/signin', ['username' => 'carla', 'password' => 'kape-mali-7']);
        $this->assertSame([401, 'login'], [$status, $r['error']]);
        $this->assertStringNotContainsString('kape-mali', json_encode($r), 'no password in an answer');
        [$status, , $r] = self::signed($key, $device, 'POST', 'sync/signin', ['username' => 'carla', 'password' => 'cashier-password']);
        $this->assertSame(200, $status, json_encode($r));
        $this->assertSame([3, 'Carla Cruz', 'carla'], [$r['person_id'], $r['name'], $r['username']]);
        $this->assertEqualsWithDelta(time(), $r['signed_in_at'], 5);
        $this->assertSame(32, strlen((string) base64_decode($r['unlock_key'], true)));
        $unlock = $r['unlock_key'];

        // the copy: made, downloaded whole and resumed from a byte
        [$status, , $manifest] = self::signed($key, $device, 'POST', 'sync/copy');
        $this->assertSame(200, $status, json_encode($manifest));
        $this->assertMatchesRegularExpression('/^[0-9a-f]{24}$/', $manifest['copy_id']);
        $this->assertSame(41, $manifest['schema']);
        [$status, $headers, $whole] = self::signed($key, $device, 'GET', 'sync/copy/' . $manifest['copy_id']);
        $this->assertSame(200, $status);
        $this->assertSame('application/gzip', $headers['content-type'] ?? '');
        $this->assertSame('bytes', $headers['accept-ranges'] ?? '');
        $this->assertSame($manifest['bytes'], strlen($whole));
        $this->assertSame($manifest['sha256'], hash('sha256', $whole));
        [$status, $headers, $rest] = self::signed($key, $device, 'GET', 'sync/copy/' . $manifest['copy_id'], null, ['Range: bytes=100-']);
        $this->assertSame(206, $status);
        $this->assertSame('bytes 100-' . ($manifest['bytes'] - 1) . '/' . $manifest['bytes'], $headers['content-range'] ?? '');
        $this->assertSame(substr($whole, 0, 100) . $rest, $whole, 'a download resumed from byte 100 is the same copy');
        [$status] = self::signed($key, $device, 'GET', 'sync/copy/' . $manifest['copy_id'], null, ['Range: bytes=' . $manifest['bytes'] . '-']);
        $this->assertSame(416, $status);
        [$status, , $r] = self::signed($key, $device, 'GET', 'sync/copy/' . str_repeat('ab', 12));
        $this->assertSame([404, 'no_copy'], [$status, $r['error']]);

        // what the copy holds: the shop, its triggers, its sync on, without the secrets and the server's own rows
        self::$state['device_dir'] = sys_get_temp_dir() . '/rpos-sync-device-' . bin2hex(random_bytes(4));
        mkdir(self::$state['device_dir'], 0700);
        $copy = self::$state['device_dir'] . '/shop.sqlite';
        file_put_contents($copy, gzdecode($whole));
        $c = new PDO('sqlite:' . $copy, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->assertSame(['ok'], $c->query('PRAGMA integrity_check')->fetchAll(PDO::FETCH_COLUMN));
        $this->assertSame(3, (int) $c->query('SELECT COUNT(*) FROM items')->fetchColumn());
        $this->assertSame([''], array_values(array_unique($c->query('SELECT password FROM employees')->fetchAll(PDO::FETCH_COLUMN))), 'no password hash leaves the server');
        $this->assertSame(0, (int) $c->query("SELECT COUNT(*) FROM app_config WHERE key IN ('smtp_pass', 'encryption_key', 'mailchimp_api_key')")->fetchColumn());
        foreach (['rpos_devices', 'rpos_device_links', 'rpos_sync_log', 'rpos_device_sigs', 'sessions'] as $table) {
            $this->assertSame(0, (int) $c->query('SELECT COUNT(*) FROM ' . $table)->fetchColumn(), $table . ' is empty in a copy');
        }
        $this->assertSame([1, 0], array_map('intval', $c->query('SELECT enabled, node FROM rpos_sync_self')->fetch(PDO::FETCH_NUM)));
        $this->assertGreaterThan(200, (int) $c->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'trigger' AND name LIKE 'rpos_sync__%'")->fetchColumn());
        $this->assertSame((int) self::pdo()->query('SELECT coalesce(max(seq), 0) FROM rpos_sync_log WHERE seq <= ' . (int) $manifest['cursor'])->fetchColumn(), $manifest['cursor']);
        // the device sets its own node (the core does it at the import)
        $c->exec('UPDATE rpos_sync_self SET node = ' . $device);
        $c = null;

        // a sale rung on the device (the server's own engine standing in for the core), pushed
        $sale = self::cli(['device-sell', $copy, '1:2,3', '40.00']);
        $sale_id = $sale['sale_id'];
        $this->assertSame(10000000001, $sale_id, 'the device numbers its sale in its own block');
        $tables = array_column($sale['ops'], 'tbl');
        foreach (['sales', 'sales_items', 'sales_items_taxes', 'sales_payments', 'sales_taxes', 'inventory', 'item_quantities', 'rpos_activity'] as $t) {
            $this->assertContains($t, $tables, $t . ' is in the device\'s log');
        }
        $ops = self::chained($sale['ops'], str_repeat('0', 64));
        $batch = ['device' => $device, 'schema' => 41, 'core' => 'php-test', 'ops' => $ops];
        $stock_before = (int) self::pdo()->query('SELECT quantity FROM item_quantities WHERE item_id = 1 AND location_id = 1')->fetchColumn();
        [$status, , $r] = self::signed($key, $device, 'POST', 'sync/push', $batch);
        $this->assertSame(200, $status, json_encode($r));
        $last = end($ops);
        $this->assertSame([$last['seq'], $last['hash'], count($ops)], [$r['applied_seq'], $r['applied_hash'], $r['applied']]);
        $this->assertSame([['sale_id' => $sale_id, 'status' => 'ok']], $r['checks'], 'the server\'s engine works the sale out the same');
        $pdo = self::pdo();
        $this->assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM sales WHERE sale_id = ' . $sale_id)->fetchColumn());
        $this->assertSame(2, (int) $pdo->query('SELECT COUNT(*) FROM sales_items WHERE sale_id = ' . $sale_id)->fetchColumn());
        $this->assertSame($stock_before - 2000, (int) $pdo->query('SELECT quantity FROM item_quantities WHERE item_id = 1 AND location_id = 1')->fetchColumn(), 'the stock moved by the sale\'s delta');
        $this->assertSame('ok', $pdo->query('SELECT status FROM rpos_sync_sale_checks WHERE sale_id = ' . $sale_id)->fetchColumn());
        $this->assertSame(count($ops), (int) $pdo->query('SELECT COUNT(*) FROM rpos_sync_log WHERE origin = 1')->fetchColumn(), 'the server logs the device\'s entries as its');
        $counts = static fn (PDO $pdo): array => array_map(static fn (string $t): int => (int) $pdo->query('SELECT COUNT(*) FROM ' . $t)->fetchColumn(), ['sales', 'sales_items', 'inventory', 'rpos_sync_log', 'rpos_activity']);
        $before = $counts($pdo);
        $stock = (int) $pdo->query('SELECT quantity FROM item_quantities WHERE item_id = 1 AND location_id = 1')->fetchColumn();

        // the same batch again: nothing changes
        [$status, , $r] = self::signed($key, $device, 'POST', 'sync/push', $batch);
        $this->assertSame(200, $status, json_encode($r));
        $this->assertSame([$last['seq'], $last['hash'], 0, []], [$r['applied_seq'], $r['applied_hash'], $r['applied'], $r['checks']]);
        $this->assertSame($before, $counts(self::pdo()));
        $this->assertSame($stock, (int) self::pdo()->query('SELECT quantity FROM item_quantities WHERE item_id = 1 AND location_id = 1')->fetchColumn());

        // a broken chain: the next sale with one entry changed after it was hashed; nothing applied
        $next = self::cli(['device-sell', $copy, '2', '10.00']);
        $ops2 = self::chained($next['ops'], $last['hash']);
        $tampered = $ops2;
        $tampered[0]['data'] = str_replace('"sale_status":0', '"sale_status":1', $tampered[0]['data']);
        [$status, , $r] = self::signed($key, $device, 'POST', 'sync/push', ['device' => $device, 'schema' => 41, 'core' => 'php-test', 'ops' => $tampered]);
        $this->assertSame([409, 'chain', $tampered[0]['seq']], [$status, $r['error'], $r['seq']]);
        $after = $counts(self::pdo());
        $after[4]--;
        $after[3]--;
        $this->assertSame($before, $after, 'nothing of a broken chain is applied (only the activity log says so, and logs that line)');
        $this->assertSame(1, (int) self::pdo()->query("SELECT COUNT(*) FROM rpos_activity WHERE action = 'sync.chain_broken'")->fetchColumn());
        $this->assertStringStartsWith('chain', (string) self::pdo()->query('SELECT last_error FROM rpos_devices WHERE device_id = 1')->fetchColumn());
        // a gap (an entry left out) breaks it the same way
        [$status, , $r] = self::signed($key, $device, 'POST', 'sync/push', ['device' => $device, 'schema' => 41, 'core' => 'php-test', 'ops' => array_slice($ops2, 1)]);
        $this->assertSame([409, 'chain'], [$status, $r['error']]);
        // the real one goes in
        [$status, , $r] = self::signed($key, $device, 'POST', 'sync/push', ['device' => $device, 'schema' => 41, 'core' => 'php-test', 'ops' => $ops2]);
        $this->assertSame(200, $status, json_encode($r));
        $this->assertSame([['sale_id' => $next['sale_id'], 'status' => 'ok']], $r['checks']);
        $this->assertSame('', (string) self::pdo()->query('SELECT last_error FROM rpos_devices WHERE device_id = 1')->fetchColumn(), 'a good push clears the problem');
        $head = end($ops2);

        // refusals: a table changed online only; a new row outside the device's block
        $refused = static fn (array $op) => self::signed($key, $device, 'POST', 'sync/push', ['device' => $device, 'schema' => 41, 'core' => 'php-test', 'ops' => self::chained([$op], $head['hash'])]);
        [$status, , $r] = $refused(['seq' => $head['seq'] + 1, 'hlc' => $head['hlc'] + 1, 'tbl' => 'employees', 'op' => 'U', 'pk' => '[3]', 'data' => '{"person_id":3,"username":"boss","deleted":0}', 'cols' => 'username', 'delta' => '']);
        $this->assertSame([409, 'refused', 'online_only'], [$status, $r['error'], $r['reason']]);
        [$status, , $r] = $refused(['seq' => $head['seq'] + 1, 'hlc' => $head['hlc'] + 1, 'tbl' => 'sales', 'op' => 'I', 'pk' => '[777]', 'data' => '{"sale_id":777}', 'cols' => '', 'delta' => '']);
        $this->assertSame([409, 'refused', 'id_block'], [$status, $r['error'], $r['reason']]);
        [$status, , $r] = $refused(['seq' => $head['seq'] + 1, 'hlc' => $head['hlc'] + 1, 'tbl' => 'rpos_phones', 'op' => 'D', 'pk' => '[1]', 'data' => '', 'cols' => '', 'delta' => '']);
        $this->assertSame([409, 'refused', 'table'], [$status, $r['error'], $r['reason']]);
        $this->assertSame((int) $head['seq'], (int) self::pdo()->query('SELECT applied_seq FROM rpos_devices WHERE device_id = 1')->fetchColumn());

        // a price changed in the browser: pulled (the device's own entries are not sent back)
        $cursor = (int) $manifest['cursor'];
        self::cli(['web-price', self::$slug, '1', '7.25']);
        [$status, , $pull] = self::signed($key, $device, 'GET', 'sync/pull?after=' . $cursor . '&limit=500');
        $this->assertSame(200, $status, json_encode($pull));
        $this->assertNotContains(1, array_column($pull['ops'], 'origin'), 'a device is never sent its own entries');
        $price = array_values(array_filter($pull['ops'], static fn (array $o): bool => $o['tbl'] === 'items' && $o['op'] === 'U'));
        $this->assertCount(1, $price);
        $this->assertSame([0, '[1]', 'unit_price'], [$price[0]['origin'], $price[0]['pk'], $price[0]['cols']]);
        $this->assertSame(725, json_decode($price[0]['data'], true)['unit_price']);
        $this->assertFalse($pull['more']);
        $this->assertGreaterThan($cursor, $pull['cursor']);
        $this->assertSame($pull['cursor'], (int) self::pdo()->query('SELECT cursor FROM rpos_devices WHERE device_id = 1')->fetchColumn());
        [, , $small] = self::signed($key, $device, 'GET', 'sync/pull?after=' . $cursor . '&limit=1');
        $this->assertTrue($small['more']);
        $this->assertLessThanOrEqual(1, count($small['ops']));

        // the latest change wins, per field: the device's older price loses to the browser's and is kept
        $older = ['seq' => $head['seq'] + 1, 'hlc' => $price[0]['hlc'] - 1000, 'tbl' => 'items', 'op' => 'U', 'pk' => '[1]',
            'data' => json_encode(['item_id' => 1, 'unit_price' => 600, 'cost_price' => 450]), 'cols' => 'unit_price,cost_price', 'delta' => ''];
        [$status, , $r] = $refused($older);
        $this->assertSame(200, $status, json_encode($r));
        $row = self::pdo()->query('SELECT unit_price, cost_price FROM items WHERE item_id = 1')->fetch();
        $this->assertSame([725, 450], [(int) $row['unit_price'], (int) $row['cost_price']], 'the later price stays; the cost no one else changed is taken');
        $conflict = self::pdo()->query('SELECT * FROM rpos_sync_conflicts')->fetch();
        $this->assertSame(['items', '[1]', 'unit_price', 1, '600'], [$conflict['tbl'], $conflict['pk'], $conflict['col'], (int) $conflict['lost_origin'], $conflict['lost_value']]);

        // the settings are online only, but for the engine's document counters: the larger number wins
        $head = self::chained([$older], $head['hash'])[0];
        $one = function (array $op) use ($key, $device, &$head): array {
            $op = self::chained([$op + ['seq' => $head['seq'] + 1, 'hlc' => $head['hlc'] + 1, 'cols' => 'value', 'delta' => '']], $head['hash'])[0];
            $answer = self::signed($key, $device, 'POST', 'sync/push', ['device' => $device, 'schema' => 41, 'core' => 'php-test', 'ops' => [$op]]);
            if ($answer[0] === 200) {
                $head = $op;
            }

            return $answer;
        };
        $counter = static fn (): ?string => self::pdo()->query("SELECT value FROM app_config WHERE key = 'last_used_quote_number'")->fetchColumn() ?: null;
        [$status, , $r] = $one(['tbl' => 'app_config', 'op' => 'I', 'pk' => '["last_used_quote_number"]', 'data' => '{"key":"last_used_quote_number","value":"7"}', 'cols' => '']);
        $this->assertSame(200, $status, json_encode($r));
        $this->assertSame('7', $counter(), 'a counter the server did not have yet');
        [$status] = $one(['tbl' => 'app_config', 'op' => 'U', 'pk' => '["last_used_quote_number"]', 'data' => '{"key":"last_used_quote_number","value":"12"}']);
        $this->assertSame(200, $status);
        $this->assertSame('12', $counter(), 'a larger number moves it on');
        $conflicts = (int) self::pdo()->query('SELECT COUNT(*) FROM rpos_sync_conflicts')->fetchColumn();
        [$status] = $one(['tbl' => 'app_config', 'op' => 'U', 'pk' => '["last_used_quote_number"]', 'data' => '{"key":"last_used_quote_number","value":"9"}', 'hlc' => (time() + 86400) * 1000000]);
        $this->assertSame(200, $status);
        $this->assertSame('12', $counter(), 'a counter never goes back, however late the change');
        $this->assertSame($conflicts + 1, (int) self::pdo()->query('SELECT COUNT(*) FROM rpos_sync_conflicts')->fetchColumn(), 'the lower number is kept as a conflict');
        [$status, , $r] = $one(['tbl' => 'app_config', 'op' => 'U', 'pk' => '["company"]', 'data' => '{"key":"company","value":"Mine"}']);
        $this->assertSame([409, 'refused', 'online_only'], [$status, $r['error'], $r['reason']], 'every other setting is online only');
        [$status, , $r] = $one(['tbl' => 'app_config', 'op' => 'D', 'pk' => '["last_used_quote_number"]', 'data' => '', 'cols' => '']);
        $this->assertSame([409, 'refused', 'online_only'], [$status, $r['error'], $r['reason']], 'a counter is never deleted by a device');
        $this->assertSame('12', $counter());

        // Office > Devices: the owner sees it, pairs another, unpairs it
        [$jar, $csrf] = self::sign_in('manager', 'manager-password');
        [$status, , $page] = self::request($jar, 'GET', 'devices');
        $this->assertSame(200, $status);
        $this->assertStringContainsString('data-rpos-device="1"', $page);
        $this->assertStringContainsString('COUNTER-1', $page);
        $this->assertStringContainsString('data-rpos-device-key="tpm"', $page);
        $this->assertStringContainsString('data-rpos-devices-pair', $page);
        [$status, , $page] = self::request($jar, 'GET', 'office');
        $this->assertStringContainsString('rpos-module-tile-devices', $page);
        [$status, , $list] = self::request($jar, 'POST', 'devices/pair', '', ['X-CSRF-Token: ' . $csrf, 'HX-Request: true']);
        $this->assertSame(200, $status);
        $this->assertMatchesRegularExpression('/data-rpos-devices-code-text>[0-9A-Z]{4}-[0-9A-Z]{4}-[0-9A-Z]{4}</', $list);
        [$jar2] = self::sign_in('carla', 'cashier-password');
        [$status] = self::request($jar2, 'GET', 'devices');
        $this->assertSame(403, $status, 'a cashier pairs no PC');
        [$status] = self::request($jar, 'POST', 'devices/revoke/1', '', ['X-CSRF-Token: ' . $csrf, 'HX-Request: true']);
        $this->assertSame(200, $status);
        [$status, , $r] = self::signed($key, $device, 'GET', 'sync/hello');
        $this->assertSame([401, 'revoked'], [$status, $r['error']]);
        [$status, , $r] = self::signed($key, $device, 'POST', 'sync/signin', ['username' => 'carla', 'password' => 'cashier-password']);
        $this->assertSame([401, 'revoked'], [$status, $r['error']], 'a revoked PC gets no unlock key');
        $this->assertSame(1, (int) self::pdo()->query("SELECT COUNT(*) FROM rpos_activity WHERE action = 'device.revoked'")->fetchColumn());
        $this->assertNotSame('', $unlock);
    }

    public function test_five_wrong_passwords_and_the_pc_waits(): void
    {
        $code = self::cli(['pair-code', self::$slug])['code'];
        [$key, $public] = self::key();
        [$status, , $r] = self::pair($key, $public, $code, 41, 'COUNTER-2');
        $this->assertSame(200, $status, json_encode($r));
        $device = (int) $r['device_id'];
        for ($i = 0; $i < 5; $i++) {
            [$status, , $r] = self::signed($key, $device, 'POST', 'sync/signin', ['username' => 'carla', 'password' => 'nope' . $i]);
            $this->assertSame([401, 'login'], [$status, $r['error']]);
        }
        [$status, , $r] = self::signed($key, $device, 'POST', 'sync/signin', ['username' => 'carla', 'password' => 'cashier-password']);
        $this->assertSame([429, 'wait'], [$status, $r['error']], 'even the right password waits');
        [$status, , $r] = self::signed($key, $device, 'POST', 'sync/signin', ['username' => 'super', 'password' => '']);
        $this->assertSame(429, $status);
    }

    public function test_a_replayed_request_is_refused(): void
    {
        $code = self::cli(['pair-code', self::$slug])['code'];
        [$key, $public] = self::key();
        [, , $r] = self::pair($key, $public, $code, 41, 'COUNTER-3');
        $device = (int) $r['device_id'];
        $time = time();
        $uri = '/' . self::$slug . '/sync/hello';
        openssl_sign("GET\n" . $uri . "\n" . $time . "\n" . hash('sha256', ''), $sig, $key, OPENSSL_ALGO_SHA256);
        $headers = ['X-Rpos-Device: ' . $device, 'X-Rpos-Time: ' . $time, 'X-Rpos-Sig: ' . base64_encode($sig)];
        [$status] = self::request(null, 'GET', 'sync/hello', '', $headers);
        $this->assertSame(200, $status);
        [$status, , $out] = self::request(null, 'GET', 'sync/hello', '', $headers);
        $this->assertSame(401, $status);
        $this->assertSame('replay', json_decode($out, true)['error']);
        [$status, , $out] = self::request(null, 'GET', 'sync/hello', '', []);
        $this->assertSame([401, 'unsigned'], [$status, json_decode($out, true)['error']]);
    }
}

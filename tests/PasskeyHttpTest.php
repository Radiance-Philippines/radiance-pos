<?php
use PHPUnit\Framework\TestCase;

/*
 * Passkeys through the real app (owner, 2026-11-09: "Passkey sign-in"; his dialog: "Username, then fingerprint",
 * "Everyone"), with a software authenticator (tests/fixtures/passkey_authenticator.php): a cashier adds one in Profile >
 * Passkeys (in the activity log), then signs in with her username and it, and the password still works; a username the
 * shop doesn't have gets the same shape of answer (one decoy id, the same each time); an answer is good once; a removed
 * passkey no longer signs in; Radiance support has no Passkeys; a paired device signs her in with it through
 * sync/passkey and gets sync/signin's own answer, the challenge good once and only for that device.
 */
require_once __DIR__ . '/../tools/new-shop.php';
require_once __DIR__ . '/fixtures/passkey_authenticator.php';

final class PasskeyHttpTest extends TestCase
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
        self::$slug = 'rpos-passkey-test-' . bin2hex(random_bytes(3));
        self::$dir = self::$repo . '/dev/tenants/' . self::$slug;
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::$port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        self::cli(['make-shop', self::$slug, (string) self::$port]);
        self::$server = [proc_open([PHP_BINARY, '-S', '127.0.0.1:' . self::$port, self::$repo . '/dev/router.php'], [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes), $pipes];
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
        // the paired devices' count a pairing wrote (#343)
        @unlink(self::$repo . '/dev/run/status/' . self::$slug . '.json');
        if (self::$dir !== '' && is_dir(self::$dir)) {
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::$dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($it as $f) {
                $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
            }
            rmdir(self::$dir);
        }
        foreach (glob(sys_get_temp_dir() . '/rpos-passkey-jar-*') ?: [] as $jar) {
            @unlink($jar);
        }
    }

    protected function setUp(): void
    {
        if (self::$server === null) {
            $this->markTestSkipped('needs proc_open and curl');
        }
    }

    private static function cli(array $args): mixed
    {
        $p = proc_open(array_merge([PHP_BINARY, self::$repo . '/dev/sync-e2e.php'], $args), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        TestCase::assertSame(0, proc_close($p), $err . $out);

        return json_decode((string) $out, true);
    }

    private static function pdo(): PDO
    {
        return new PDO('sqlite:' . self::$dir . '/pos.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    }

    /** @return array{0: int, 1: string} [status, body] */
    private static function request(string $jar, string $method, string $path, array|string|null $body = null, array $headers = []): array
    {
        $ch = curl_init('http://127.0.0.1:' . self::$port . '/' . self::$slug . '/' . $path);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers]
            + ($body !== null ? [CURLOPT_POSTFIELDS => is_array($body) ? http_build_query($body) : $body] : []));
        $out = (string) curl_exec($ch);

        return [(int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), $out];
    }

    /** A JSON POST with the session's token: [status, the JSON answer] */
    private static function json(string $jar, string $path, string $token, array $body): array
    {
        [$status, $out] = self::request($jar, 'POST', $path, (string) json_encode($body), ['Content-Type: application/json', 'X-CSRF-Token: ' . $token]);

        return [$status, (array) json_decode($out, true)];
    }

    private static function jar(): string
    {
        return sys_get_temp_dir() . '/rpos-passkey-jar-' . bin2hex(random_bytes(4));
    }

    /** The sign-in page's own token: [jar, token] */
    private static function login_page(): array
    {
        $jar = self::jar();
        [, $page] = self::request($jar, 'GET', 'login');
        preg_match('/name="csrf_token" value="([0-9a-f]+)"/', $page, $m);

        return [$jar, $m[1] ?? '', $page];
    }

    /** Signed in with the password: [jar, the session's token] */
    private static function sign_in(string $username, string $password): array
    {
        [$jar, $token] = self::login_page();
        [$status] = self::request($jar, 'POST', 'login/submit', ['username' => $username, 'password' => $password, 'csrf_token' => $token]);
        TestCase::assertSame(302, $status, 'signed in as ' . $username);
        [, $page] = self::request($jar, 'GET', 'home');
        preg_match('/<meta name="csrf-token" content="([0-9a-f]+)"/', $page, $m);

        return [$jar, $m[1] ?? ''];
    }

    private static function signed_in(string $jar): bool
    {
        [$status] = self::request($jar, 'GET', 'home');

        return $status === 200;
    }

    public function test_a_cashier_adds_a_passkey_signs_in_with_it_and_removes_it(): void
    {
        $origin = 'http://127.0.0.1:' . self::$port;
        $phone = new PasskeyAuthenticator('127.0.0.1', $origin);

        // Profile > Passkeys: the block, a passkey made and kept, in the activity log
        [$jar, $token] = self::sign_in('carla', 'cashier-password');
        [, $profile] = self::request($jar, 'GET', 'home/profile', null, ['HX-Request: true']);
        $this->assertStringContainsString('data-rpos-passkeys', $profile);
        $this->assertStringContainsString('No passkey yet.', $profile);
        // the password asked again first (the owner's answer)
        [$status, $r] = self::json($jar, 'home/passkey_options', $token, []);
        $this->assertSame([401, 'Type your password first, then add the passkey.'], [$status, $r['message'] ?? null]);
        [$status, $r] = self::json($jar, 'home/passkey_options', $token, ['password' => 'wrong-one']);
        $this->assertSame([401, "That isn't your password. Type it again."], [$status, $r['message'] ?? null]);
        [$status, $r] = self::json($jar, 'home/passkey_options', $token, ['password' => 'cashier-password']);
        $this->assertSame(200, $status, json_encode($r));
        $this->assertSame(['127.0.0.1', 'carla · Sync Test Pharmacy', 'Carla Cruz', 'required', 'required'], [$r['options']['rp']['id'], $r['options']['user']['name'], $r['options']['user']['displayName'], $r['options']['authenticatorSelection']['userVerification'], $r['options']['authenticatorSelection']['residentKey']]);
        $this->assertSame(43, strlen($r['options']['user']['id']), 'a random handle, 32 bytes');
        $this->assertSame($r['options']['user']['id'], (string) self::pdo()->query('SELECT user_handle FROM rpos_person_auth WHERE person_id = 3')->fetchColumn(), 'kept, the same each time');
        $this->assertSame([-7, -257, -8], array_column($r['options']['pubKeyCredParams'], 'alg'));
        [$status, $r] = self::json($jar, 'home/passkey_add', $token, ['name' => 'Counter PC', 'credential' => $phone->create($r['options'])]);
        $this->assertSame(200, $status, json_encode($r));
        $this->assertTrue($r['ok']);
        $this->assertStringContainsString('Counter PC', $r['html']);
        $this->assertSame([3, 'Counter PC'], array_values(self::pdo()->query("SELECT person_id, summary FROM rpos_activity WHERE action = 'passkey.added' ORDER BY activity_id LIMIT 1")->fetch(PDO::FETCH_NUM)));
        [$status, $r] = self::json($jar, 'home/passkey_add', $token, ['credential' => $phone->create(['challenge' => 'x'])]);
        $this->assertSame([422, false], [$status, $r['ok']], 'no challenge asked: refused');

        // signing in: the username, then the passkey
        [$jar2, $token2, $page] = self::login_page();
        $this->assertStringContainsString('data-rpos-passkey-signin', $page);
        $this->assertStringContainsString('js/rpos-passkey.js', $page);
        [$status, $r] = self::json($jar2, 'login/passkey_options', $token2, ['username' => 'carla']);
        $this->assertSame(200, $status, json_encode($r));
        $this->assertSame([$phone->credential_id()], array_column($r['options']['allowCredentials'], 'id'), 'only her passkeys');
        [$status, $r] = self::json($jar2, 'login/passkey', $token2, ['credential' => $phone->get($r['options']['challenge'])]);
        $this->assertSame([200, true], [$status, $r['ok'] ?? null], json_encode($r));
        $this->assertTrue(self::signed_in($jar2));
        $line = self::pdo()->query("SELECT person_id, summary FROM rpos_activity WHERE action = 'auth.sign_in' ORDER BY activity_id DESC LIMIT 1")->fetch(PDO::FETCH_NUM);
        $this->assertSame([3, 'carla · passkey: Counter PC'], array_values($line));
        $this->assertNotNull(self::pdo()->query("SELECT last_used_at FROM rpos_passkeys")->fetchColumn());

        // an answer is good once; another site's passkey never
        [$jar3, $token3] = self::login_page();
        [, $r] = self::json($jar3, 'login/passkey_options', $token3, ['username' => 'carla']);
        $answer = $phone->get($r['options']['challenge']);
        self::json($jar3, 'login/passkey', $token3, ['credential' => $answer]);
        [$jar4, $token4] = self::login_page();
        self::json($jar4, 'login/passkey_options', $token4, ['username' => 'carla']);
        [$status, $r] = self::json($jar4, 'login/passkey', $token4, ['credential' => $answer]);
        $this->assertSame([401, false], [$status, $r['ok']], 'an old answer');
        $this->assertFalse(self::signed_in($jar4));
        [$jar5, $token5] = self::login_page();
        [, $r] = self::json($jar5, 'login/passkey_options', $token5, ['username' => 'carla']);
        [$status] = self::json($jar5, 'login/passkey', $token5, ['credential' => (new PasskeyAuthenticator('evil.example', 'https://evil.example'))->get($r['options']['challenge'])]);
        $this->assertSame(401, $status);

        // a username the shop doesn't have, or Radiance support's: the same shape, one decoy id, the same each time
        [$jar6, $token6] = self::login_page();
        [$status, $a] = self::json($jar6, 'login/passkey_options', $token6, ['username' => 'nobody']);
        [, $b] = self::json($jar6, 'login/passkey_options', $token6, ['username' => 'nobody']);
        [, $super] = self::json($jar6, 'login/passkey_options', $token6, ['username' => 'super']);
        $this->assertSame(200, $status);
        $this->assertCount(1, $a['options']['allowCredentials']);
        $this->assertSame($a['options']['allowCredentials'], $b['options']['allowCredentials']);
        $this->assertCount(1, $super['options']['allowCredentials']);
        [$status, $r] = self::json($jar6, 'login/passkey_options', $token6, ['username' => '']);
        $this->assertSame([422, 'Type your username first, then use your passkey.'], [$status, $r['message']]);

        // the password still works
        [$jar7] = self::sign_in('carla', 'cashier-password');
        $this->assertTrue(self::signed_in($jar7));

        // removed: it no longer signs in
        $id = (int) self::pdo()->query('SELECT passkey_id FROM rpos_passkeys')->fetchColumn();
        [$status, $html] = self::request($jar, 'POST', 'home/passkey_remove', ['passkey_id' => (string) $id], ['X-CSRF-Token: ' . $token, 'HX-Request: true']);
        $this->assertSame(200, $status);
        $this->assertStringContainsString('No passkey yet.', $html);
        $this->assertSame('3', (string) self::pdo()->query("SELECT person_id FROM rpos_activity WHERE action = 'passkey.removed'")->fetchColumn());
        [$jar8, $token8] = self::login_page();
        [, $r] = self::json($jar8, 'login/passkey_options', $token8, ['username' => 'carla']);
        $this->assertNotSame([$phone->credential_id()], array_column($r['options']['allowCredentials'], 'id'));
        [$status] = self::json($jar8, 'login/passkey', $token8, ['credential' => $phone->get($r['options']['challenge'])]);
        $this->assertSame(401, $status);
    }

    public function test_a_paired_device_signs_her_in_with_her_passkey(): void
    {
        $origin = 'http://127.0.0.1:' . self::$port;
        // a device paired, its requests signed (with a person: their own X-Rpos-Person)
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $public = preg_replace('/-----[^-]+-----|\s/', '', openssl_pkey_get_details($key)['key']);
        $sent = [];
        $signed = function (int $device, string $method, string $path, ?array $json, string $person = '') use ($key, &$sent): array {
            $body = $json === null ? '' : (string) json_encode($json, JSON_UNESCAPED_SLASHES);
            $uri = '/' . self::$slug . '/' . $path;
            // the same request signed for the same second is a replay: a request sent again goes a second further back
            $request = $method . $path . $body . $person;
            $time = $sent[$request] = min(time(), ($sent[$request] ?? PHP_INT_MAX) - 1);
            openssl_sign($method . "\n" . $uri . "\n" . $time . "\n" . hash('sha256', $body) . "\n" . $person, $sig, $key, OPENSSL_ALGO_SHA256);
            $headers = ['Content-Type: application/json', 'X-Rpos-Device: ' . $device, 'X-Rpos-Time: ' . $time, 'X-Rpos-Sig: ' . base64_encode($sig)];
            if ($person !== '') {
                $headers[] = 'X-Rpos-Person: ' . $person;
            }
            $ch = curl_init('http://127.0.0.1:' . self::$port . $uri);
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers] + ($method === 'POST' ? [CURLOPT_POSTFIELDS => $body] : []));
            $out = (string) curl_exec($ch);

            return [(int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), (array) json_decode($out, true)];
        };
        $code = self::cli(['pair-code', self::$slug])['code'];
        [$status, $r] = $signed(0, 'POST', 'sync/pair', ['code' => $code, 'public_key' => $public, 'key_store' => 'strongbox', 'name' => 'S24', 'platform' => 'android', 'app_version' => '0.1.0', 'schema' => 41]);
        $this->assertSame(200, $status, json_encode($r));
        $device = (int) $r['device_id'];
        $this->assertSame(1, (int) self::pdo()->query('SELECT platform_unlock FROM rpos_devices WHERE device_id = ' . $device)->fetchColumn(), 'a phone: fingerprint unlock on');

        // her password sign-in carries password_at, method and the switch
        [$status, $r] = $signed($device, 'POST', 'sync/signin', ['username' => 'carla', 'password' => 'cashier-password']);
        $this->assertSame(200, $status, json_encode($r));
        $this->assertSame(['password', ['platform_unlock' => true]], [$r['method'], $r['device']]);
        $this->assertArrayHasKey('password_at', $r);
        $person = '3.' . $r['person_token'];

        // her Profile on the device: none yet; the password again, then one added there
        [$status, $r] = $signed($device, 'GET', 'sync/passkeys', null, $person);
        $this->assertSame([200, []], [$status, $r['passkeys'] ?? null], json_encode($r));
        [$status, $r] = $signed($device, 'POST', 'sync/passkeys/options', ['password' => 'wrong-one'], $person);
        $this->assertSame([401, 'login'], [$status, $r['error']]);
        [$status, $o] = $signed($device, 'POST', 'sync/passkeys/options', ['password' => 'cashier-password'], $person);
        $this->assertSame(200, $status, json_encode($o));
        $phone = new PasskeyAuthenticator('127.0.0.1', $origin);
        $made = $phone->create($o['options']);
        // the browser's own RegistrationResponseJSON shape
        $json = ['id' => $made['id'], 'rawId' => $made['id'], 'type' => 'public-key', 'response' => ['clientDataJSON' => $made['clientDataJSON'], 'attestationObject' => $made['attestationObject']]];
        [$status, $r] = $signed($device, 'POST', 'sync/passkeys/add', ['challenge_id' => $o['challenge_id'], 'name' => 'S24', 'credential' => $json], $person);
        $this->assertSame(200, $status, json_encode($r));
        $this->assertSame('S24', $r['passkeys'][0]['name']);
        $passkey_id = $r['passkeys'][0]['id'];
        [$status, $r] = $signed($device, 'POST', 'sync/passkeys/add', ['challenge_id' => $o['challenge_id'], 'name' => 'S24', 'credential' => $json], $person);
        $this->assertSame([409, 'challenge'], [$status, $r['error']], 'a challenge once');
        // the password asked again counts in the device's 5 in 10 minutes and is refused past them, even a right one
        // (PASSKEYS.md §9 item 9: a person's token alone must not let anyone keep guessing their password here)
        self::pdo()->exec('UPDATE rpos_devices SET signin_fails = 5, signin_fail_at = ' . time() . ' WHERE device_id = ' . $device);
        [$status, $r] = $signed($device, 'POST', 'sync/passkeys/options', ['password' => 'cashier-password'], $person);
        $this->assertSame([429, 'wait'], [$status, $r['error'] ?? null]);
        self::pdo()->exec('UPDATE rpos_devices SET signin_fails = 0, signin_fail_at = 0 WHERE device_id = ' . $device);

        // the sign-in: her person tile (person_id) or her username
        [$status, $r] = $signed($device, 'POST', 'sync/passkey/challenge', ['person_id' => 2]);
        $this->assertSame([409, 'no_passkey'], [$status, $r['error']], 'the manager has none');
        [$status, $r] = $signed($device, 'POST', 'sync/passkey/challenge', ['username' => '']);
        $this->assertSame([400, 'body'], [$status, $r['error']]);
        [$status, $c] = $signed($device, 'POST', 'sync/passkey/challenge', ['person_id' => 3]);
        $this->assertSame(200, $status, json_encode($c));
        $this->assertSame(['127.0.0.1', 'required', [$phone->credential_id()]], [$c['options']['rpId'], $c['options']['userVerification'], array_column($c['options']['allowCredentials'], 'id')]);
        $a = $phone->get($c['options']['challenge']);
        // the browser's own AuthenticationResponseJSON shape
        $assertion = ['id' => $a['id'], 'rawId' => $a['id'], 'type' => 'public-key', 'response' => ['clientDataJSON' => $a['clientDataJSON'], 'authenticatorData' => $a['authenticatorData'], 'signature' => $a['signature'], 'userHandle' => $o['options']['user']['id']]];
        [$status, $r] = $signed($device, 'POST', 'sync/passkey/signin', ['challenge_id' => $c['challenge_id'], 'credential' => $assertion]);
        $this->assertSame(200, $status, json_encode($r));
        $this->assertSame([3, 'Carla Cruz', 'carla', 'passkey', ['platform_unlock' => true]], [$r['person_id'], $r['name'], $r['username'], $r['method'], $r['device']]);
        $this->assertSame(32, strlen((string) base64_decode($r['unlock_key'], true)), 'the device\'s unlock key, as sync/signin');
        $this->assertStringContainsString('passkey: S24', (string) self::pdo()->query("SELECT summary FROM rpos_activity WHERE action = 'device.signed_in' ORDER BY activity_id DESC LIMIT 1")->fetchColumn());
        $person = '3.' . $r['person_token'];
        [$status, $r] = $signed($device, 'POST', 'sync/passkey/signin', ['challenge_id' => $c['challenge_id'], 'credential' => $assertion]);
        $this->assertSame([409, 'challenge'], [$status, $r['error']], 'the challenge is good once');
        [, $c2] = $signed($device, 'POST', 'sync/passkey/challenge', ['username' => 'carla']);
        $other = $assertion;
        $other['response']['userHandle'] = \Radiance\Passkey::b64url(random_bytes(32));
        $other['response'] = array_merge($other['response'], array_intersect_key($phone->get($c2['options']['challenge']), ['clientDataJSON' => 1, 'authenticatorData' => 1, 'signature' => 1]));
        [$status, $r] = $signed($device, 'POST', 'sync/passkey/signin', ['challenge_id' => $c2['challenge_id'], 'credential' => $other]);
        $this->assertSame([401, 'passkey'], [$status, $r['error']], 'another person\'s handle');

        // Office > Devices: the switch, in pull
        [$manager] = self::sign_in('manager', 'manager-password');
        [, $page] = self::request($manager, 'GET', 'devices');
        preg_match('/<meta name="csrf-token" content="([0-9a-f]+)"/', $page, $m);
        [$status, $html] = self::request($manager, 'POST', 'devices/unlock/' . $device, ['on' => '0'], ['X-CSRF-Token: ' . ($m[1] ?? ''), 'HX-Request: true']);
        $this->assertSame(200, $status);
        $this->assertStringContainsString('data-rpos-device-unlock="off"', $html);
        [$status, $r] = $signed($device, 'GET', 'sync/pull?after=0&limit=1', null, $person);
        $this->assertSame([200, ['platform_unlock' => false]], [$status, $r['device'] ?? null], json_encode(array_keys($r)));

        // her password changed on the web: password_at set, her device tokens ended
        [$jar, $token] = self::sign_in('carla', 'cashier-password');
        [$status] = self::request($jar, 'POST', 'home/save_password', ['current_password' => 'cashier-password', 'password' => 'new-cashier-pw-1', 'repeat_password' => 'new-cashier-pw-1'], ['X-CSRF-Token: ' . $token, 'HX-Request: true']);
        $this->assertSame(200, $status);
        $this->assertNotNull(self::pdo()->query('SELECT password_at FROM rpos_person_auth WHERE person_id = 3')->fetchColumn());
        [$status, $r] = $signed($device, 'GET', 'sync/passkeys', null, $person);
        $this->assertSame([401, 'person'], [$status, $r['error']], 'her token on the device ended');
        self::pdo()->exec("UPDATE employees SET password = '" . password_hash('cashier-password', PASSWORD_BCRYPT, ['cost' => 4]) . "' WHERE person_id = 3");
        [$status, $r] = $signed($device, 'POST', 'sync/signin', ['username' => 'carla', 'password' => 'cashier-password']);
        $this->assertSame(200, $status, json_encode($r));
        $this->assertIsInt($r['password_at']);

        // removed from the device's Profile
        [$status, $r] = $signed($device, 'POST', 'sync/passkeys/' . $passkey_id . '/remove', null, '3.' . $r['person_token']);
        $this->assertSame([200, []], [$status, $r['passkeys'] ?? null], json_encode($r));
    }

    public function test_radiance_support_has_no_passkeys(): void
    {
        $this->assertSame(0, (int) self::pdo()->query('SELECT COUNT(*) FROM rpos_passkey_challenges WHERE expires_at < 0')->fetchColumn());
        $super = (int) self::pdo()->query("SELECT person_id FROM employees WHERE username = 'super'")->fetchColumn();
        $this->assertGreaterThan(0, $super);
        $this->assertSame(0, (int) self::pdo()->query('SELECT COUNT(*) FROM rpos_passkeys WHERE person_id = ' . $super)->fetchColumn());
    }
}

<?php
use PHPUnit\Framework\TestCase;

/*
 * A shop's admin still on the password the shop was made with sets their own at the next sign-in, through the real app
 * (owner, 2026-11-10; core/NewPassword, modules/login, modules/guard, modules/sync):
 *   - the web: signed in, every page (plain or HTMX) is the step; a wrong current password changes nothing; a short,
 *     mismatched or unchanged new one is refused in Profile's words; sign-out stays; saved, the new password works and
 *     the old one doesn't, Home opens, nothing is asked any more and the activity log says so (never the password);
 *   - the apps: sync/signin of someone asked is 403 new_password and mints no token (the right password counted as
 *     passed, the device's old token still good); so is a passkey sign-in; sync/new_password answers 401, 422, 200 with
 *     a token (the old one ended) and 409 not_due.
 * The test shop's owner (dev/sync-e2e.php make-shop: manager / manager-password, person 2) is asked with admin-due.
 */
require_once __DIR__ . '/fixtures/passkey_authenticator.php';

final class NewPasswordHttpTest extends TestCase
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
        self::$slug = 'rpos-newpw-test-' . bin2hex(random_bytes(3));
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
        if (self::$dir !== '' && is_dir(self::$dir)) {
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::$dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($it as $f) {
                $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
            }
            rmdir(self::$dir);
        }
        foreach (glob(sys_get_temp_dir() . '/rpos-newpw-jar-*') ?: [] as $jar) {
            @unlink($jar);
        }
    }

    protected function setUp(): void
    {
        if (self::$server === null) {
            $this->markTestSkipped('needs proc_open and curl');
        }
        // every test from the owner's own password, asked for a new one
        self::pdo()->exec("UPDATE employees SET password = '" . password_hash('manager-password', PASSWORD_BCRYPT, ['cost' => 4]) . "', hash_version = 2 WHERE person_id = 2");
        $this->assertSame(['person_id' => 2, 'due' => true], self::cli(['admin-due', self::$slug]));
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

    private static function asked(): bool
    {
        return self::pdo()->query('SELECT new_password_due FROM rpos_person_auth WHERE person_id = 2')->fetchColumn() !== null;
    }

    /** @return array{0: int, 1: string, 2: array<string, string>} [status, body, headers (lower-case names)] */
    private static function request(string $jar, string $method, string $path, array|string|null $body = null, array $headers = []): array
    {
        $ch = curl_init('http://127.0.0.1:' . self::$port . '/' . self::$slug . '/' . $path);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 30, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers]
            + ($body !== null ? [CURLOPT_POSTFIELDS => is_array($body) ? http_build_query($body) : $body] : []));
        $out = (string) curl_exec($ch);
        $size = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $head = [];
        foreach (explode("\r\n", substr($out, 0, $size)) as $line) {
            if (str_contains($line, ':')) {
                [$name, $value] = explode(':', $line, 2);
                $head[strtolower(trim($name))] = trim($value);
            }
        }

        return [(int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), substr($out, $size), $head];
    }

    private static function url(string $path): string
    {
        return 'http://127.0.0.1:' . self::$port . '/' . self::$slug . '/' . $path;
    }

    private static function token(string $page): string
    {
        preg_match('/name="csrf_token" value="([0-9a-f]+)"/', $page, $m);

        return $m[1] ?? '';
    }

    /** Signed in on the sign-in page: the jar */
    private static function sign_in(string $username, string $password): string
    {
        $jar = sys_get_temp_dir() . '/rpos-newpw-jar-' . bin2hex(random_bytes(4));
        [, $page] = self::request($jar, 'GET', 'login');
        [$status, , $head] = self::request($jar, 'POST', 'login/submit', ['username' => $username, 'password' => $password, 'csrf_token' => self::token($page)]);
        TestCase::assertSame(302, $status);
        TestCase::assertSame(self::url(''), $head['location'] ?? null);

        return $jar;
    }

    /** The session's cookie in the jar */
    private static function session_id(string $jar): string
    {
        foreach (file($jar, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            $cols = explode("\t", $line);
            if (count($cols) === 7 && str_starts_with($cols[5], 'rpos_')) {
                return $cols[6];
            }
        }

        return '';
    }

    public function test_the_web_asks_first_and_never_locks_anyone_out(): void
    {
        $jar = self::sign_in('manager', 'manager-password');
        // every page is the step: a page, the sign-in page, an HTMX request, a POST
        foreach (['', 'home', 'sales', 'login', 'clock', 'home/profile'] as $path) {
            [$status, , $head] = self::request($jar, 'GET', $path);
            $this->assertSame([302, self::url('login/new_password')], [$status, $head['location'] ?? null], $path);
        }
        [$status, $body, $head] = self::request($jar, 'GET', 'home', null, ['HX-Request: true']);
        $this->assertSame([403, self::url('login/new_password'), ''], [$status, $head['hx-redirect'] ?? null, $body], 'HTMX: the whole page goes there');
        [$status, $page] = self::request($jar, 'GET', 'login/new_password');
        $this->assertSame(200, $status);
        $this->assertStringContainsString('data-rpos-new-password', $page);
        $this->assertStringContainsString('The password given when this shop was made must be replaced. Choose one only you know.', $page);
        foreach (['current_password', 'password', 'repeat_password'] as $field) {
            $this->assertStringContainsString('name="' . $field . '" type="password"', $page);
        }
        $this->assertStringContainsString('action="' . self::url('login/logout') . '"', $page, 'sign-out stays');
        $this->assertDoesNotMatchRegularExpression('/<script[^>]*\bsrc=/', $page, 'a plain form: no script of its own');
        $token = self::token($page);
        [$status, , $head] = self::request($jar, 'POST', 'home/save_password', ['current_password' => 'manager-password', 'password' => 'my-own-password', 'repeat_password' => 'my-own-password', 'csrf_token' => $token]);
        $this->assertSame([302, self::url('login/new_password')], [$status, $head['location'] ?? null], 'not around the step through Profile');
        [$status] = self::request($jar, 'POST', 'login/new_password', ['current_password' => 'manager-password', 'password' => 'my-own-password', 'repeat_password' => 'my-own-password']);
        $this->assertSame(403, $status, 'the CSRF token as every form');

        // a wrong current password changes nothing, logged as a refused sign-in (never what was typed)
        $hash = (string) self::pdo()->query('SELECT password FROM employees WHERE person_id = 2')->fetchColumn();
        [$status, $page] = self::request($jar, 'POST', 'login/new_password', ['current_password' => 'not-it', 'password' => 'my-own-password', 'repeat_password' => 'my-own-password', 'csrf_token' => $token]);
        $this->assertSame(200, $status);
        $this->assertStringContainsString(htmlspecialchars("The password now isn't right.", ENT_QUOTES), $page);
        $this->assertSame($hash, (string) self::pdo()->query('SELECT password FROM employees WHERE person_id = 2')->fetchColumn());
        $this->assertTrue(self::asked());
        $this->assertSame('manager · new password: the current one was wrong', (string) self::pdo()->query("SELECT summary FROM rpos_activity WHERE action = 'auth.failed' ORDER BY activity_id DESC LIMIT 1")->fetchColumn());
        // Profile's rules, in its words
        foreach ([
            ['short', 'short', 'The password needs at least 8 characters.'],
            ['my-own-password', 'my-own-passwrod', "The two passwords aren't the same."],
            ['manager-password', 'manager-password', 'The new password has to be different from the one now.'],
            [str_repeat('x', 73), str_repeat('x', 73), 'Password must be at most 72 characters long.'],
        ] as [$new, $again, $words]) {
            [$status, $page] = self::request($jar, 'POST', 'login/new_password', ['current_password' => 'manager-password', 'password' => $new, 'repeat_password' => $again, 'csrf_token' => $token]);
            $this->assertSame(200, $status, $words);
            $this->assertStringContainsString(htmlspecialchars($words, ENT_QUOTES), $page);
        }
        $this->assertSame($hash, (string) self::pdo()->query('SELECT password FROM employees WHERE person_id = 2')->fetchColumn());
        [$status, , $head] = self::request($jar, 'GET', 'home');
        $this->assertSame([302, self::url('login/new_password')], [$status, $head['location'] ?? null], 'still asked');

        // signing out stays open
        $other = self::sign_in('manager', 'manager-password');
        [, $page] = self::request($other, 'GET', 'login/new_password');
        [$status, , $head] = self::request($other, 'POST', 'login/logout', ['csrf_token' => self::token($page)]);
        $this->assertSame([302, self::url('login')], [$status, $head['location'] ?? null]);
        [$status, , $head] = self::request($other, 'GET', 'home');
        $this->assertSame([302, self::url('login')], [$status, $head['location'] ?? null], 'signed out');

        // saved: a new session id, Home, nothing asked, the activity line
        $before = self::session_id($jar);
        [$status, , $head] = self::request($jar, 'POST', 'login/new_password', ['current_password' => 'manager-password', 'password' => 'my-own-password', 'repeat_password' => 'my-own-password', 'csrf_token' => $token]);
        $this->assertSame([302, self::url('')], [$status, $head['location'] ?? null]);
        $this->assertNotSame($before, self::session_id($jar), 'a new session id');
        [$status, $home] = self::request($jar, 'GET', 'home');
        $this->assertSame(200, $status);
        $this->assertStringContainsString('Your new password is saved.', $home);
        $this->assertFalse(self::asked());
        $this->assertNotNull(self::pdo()->query('SELECT password_at FROM rpos_person_auth WHERE person_id = 2')->fetchColumn());
        $this->assertSame([2, 'manager · in place of the password the shop was made with · web'],
            array_values(self::pdo()->query("SELECT person_id, summary FROM rpos_activity WHERE action = 'auth.new_password' ORDER BY activity_id DESC LIMIT 1")->fetch(PDO::FETCH_NUM)));
        $this->assertSame(0, (int) self::pdo()->query("SELECT COUNT(*) FROM rpos_activity WHERE summary LIKE '%my-own-password%' OR summary LIKE '%manager-password%' OR after_json LIKE '%my-own-password%'")->fetchColumn(),
            'never a password in the log');
        [$status, , $head] = self::request($jar, 'GET', 'login/new_password');
        $this->assertSame([302, self::url('')], [$status, $head['location'] ?? null], 'nothing to ask any more');

        // the new password signs in straight to Home; the old one no more
        $again = self::sign_in('manager', 'my-own-password');
        [$status] = self::request($again, 'GET', 'home');
        $this->assertSame(200, $status);
        $old = sys_get_temp_dir() . '/rpos-newpw-jar-' . bin2hex(random_bytes(4));
        [, $page] = self::request($old, 'GET', 'login');
        [$status, , $head] = self::request($old, 'POST', 'login/submit', ['username' => 'manager', 'password' => 'manager-password', 'csrf_token' => self::token($page)]);
        $this->assertSame([302, self::url('login')], [$status, $head['location'] ?? null], 'the old password refused');

        // the cashier was never asked
        [$status] = self::request(self::sign_in('carla', 'cashier-password'), 'GET', 'home');
        $this->assertSame(200, $status);
    }

    public function test_the_apps_get_no_token_until_the_new_password(): void
    {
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
        $fails = static fn (): int => (int) self::pdo()->query('SELECT signin_fails FROM rpos_devices WHERE device_id = ' . $device)->fetchColumn();
        $token_hash = static fn (): ?string => ($h = self::pdo()->query('SELECT token_hash FROM rpos_device_people WHERE revoked_at IS NULL AND person_id = 2 AND device_id = ' . $device)->fetchColumn()) === false ? null : (string) $h;

        // before the release: the owner signed in on the device, with a passkey added there (their Profile on the device)
        self::pdo()->exec('UPDATE rpos_person_auth SET new_password_due = NULL WHERE person_id = 2');
        [$status, $r] = $signed($device, 'POST', 'sync/signin', ['username' => 'manager', 'password' => 'manager-password']);
        $this->assertSame(200, $status, json_encode($r));
        $old = '2.' . $r['person_token'];
        $phone = new PasskeyAuthenticator('127.0.0.1', 'http://127.0.0.1:' . self::$port);
        [, $o] = $signed($device, 'POST', 'sync/passkeys/options', ['password' => 'manager-password'], $old);
        $made = $phone->create($o['options']);
        [$status] = $signed($device, 'POST', 'sync/passkeys/add', ['challenge_id' => $o['challenge_id'], 'name' => 'S24',
            'credential' => ['id' => $made['id'], 'rawId' => $made['id'], 'type' => 'public-key', 'response' => ['clientDataJSON' => $made['clientDataJSON'], 'attestationObject' => $made['attestationObject']]]], $old);
        $this->assertSame(200, $status);
        $this->assertSame(['person_id' => 2, 'due' => true], self::cli(['admin-due', self::$slug]));

        // signin: 403 new_password, no token, the right password counted as passed; the token from before still works
        self::pdo()->exec('UPDATE rpos_devices SET signin_fails = 3, signin_fail_at = ' . time() . ' WHERE device_id = ' . $device);
        $minted = $token_hash();
        [$status, $r] = $signed($device, 'POST', 'sync/signin', ['username' => 'manager', 'password' => 'manager-password']);
        $this->assertSame([403, ['ok' => false, 'error' => 'new_password', 'message' => 'The password given when this shop was made must be replaced. Choose a new one only you know.', 'username' => 'manager']], [$status, $r]);
        $this->assertSame([0, $minted], [$fails(), $token_hash()], 'passed, and no new token');
        [$status] = $signed($device, 'GET', 'sync/passkeys', null, $old);
        $this->assertSame(200, $status, 'the offline sign-in keeps working until the new password');
        // the passkey sign-in too
        [, $c] = $signed($device, 'POST', 'sync/passkey/challenge', ['person_id' => 2]);
        $a = $phone->get($c['options']['challenge']);
        [$status, $r] = $signed($device, 'POST', 'sync/passkey/signin', ['challenge_id' => $c['challenge_id'],
            'credential' => ['id' => $a['id'], 'rawId' => $a['id'], 'type' => 'public-key', 'response' => ['clientDataJSON' => $a['clientDataJSON'], 'authenticatorData' => $a['authenticatorData'], 'signature' => $a['signature'], 'userHandle' => $o['options']['user']['id']]]]);
        $this->assertSame([403, 'new_password', 'manager'], [$status, $r['error'] ?? null, $r['username'] ?? null], json_encode($r));
        $this->assertSame($minted, $token_hash());

        // sync/new_password: a wrong password is signin's refusal, counted
        [$status, $r] = $signed($device, 'POST', 'sync/new_password', ['username' => 'manager', 'password' => 'not-it', 'new_password' => 'my-own-password']);
        $this->assertSame([401, 'login'], [$status, $r['error'] ?? null]);
        $this->assertSame(1, $fails());
        [$status, $r] = $signed($device, 'POST', 'sync/new_password', ['username' => 'nobody', 'password' => 'manager-password', 'new_password' => 'my-own-password']);
        $this->assertSame([401, 'login'], [$status, $r['error'] ?? null]);
        // a new one that breaks Profile's rules: 422, its words; nothing changed, no token
        foreach ([['short', 'The password needs at least 8 characters.'], ['manager-password', 'The new password has to be different from the one now.'], [str_repeat('x', 73), 'Password must be at most 72 characters long.']] as [$new, $words]) {
            [$status, $r] = $signed($device, 'POST', 'sync/new_password', ['username' => 'manager', 'password' => 'manager-password', 'new_password' => $new]);
            $this->assertSame([422, ['ok' => false, 'error' => 'password', 'message' => $words]], [$status, $r]);
        }
        $this->assertSame([0, $minted, true], [$fails(), $token_hash(), self::asked()]);
        // the cashier was never asked
        [$status, $r] = $signed($device, 'POST', 'sync/new_password', ['username' => 'carla', 'password' => 'cashier-password', 'new_password' => 'carla-own-password']);
        $this->assertSame([409, 'not_due'], [$status, $r['error'] ?? null]);

        // set: signin's own answer with a new token; the old token ended, nothing asked, the activity line names the device
        [$status, $r] = $signed($device, 'POST', 'sync/new_password', ['username' => 'manager', 'password' => 'manager-password', 'new_password' => 'my-own-password']);
        $this->assertSame(200, $status, json_encode($r));
        $this->assertSame([true, 2, 'manager', 'password'], [$r['ok'], $r['person_id'], $r['username'], $r['method']]);
        $this->assertSame(43, strlen($r['person_token']));
        $this->assertIsInt($r['password_at']);
        $this->assertFalse(self::asked());
        [$status, $e] = $signed($device, 'GET', 'sync/passkeys', null, $old);
        $this->assertSame([401, 'person'], [$status, $e['error'] ?? null], 'the token from before ended with the old password');
        [$status] = $signed($device, 'GET', 'sync/passkeys', null, '2.' . $r['person_token']);
        $this->assertSame(200, $status);
        $this->assertSame('manager · in place of the password the shop was made with · S24',
            (string) self::pdo()->query("SELECT summary FROM rpos_activity WHERE action = 'auth.new_password' ORDER BY activity_id DESC LIMIT 1")->fetchColumn());
        $this->assertSame(0, (int) self::pdo()->query("SELECT COUNT(*) FROM rpos_activity WHERE summary LIKE '%my-own-password%' OR summary LIKE '%manager-password%'")->fetchColumn());

        // once: not asked any more (409), and the new password signs in
        [$status, $r] = $signed($device, 'POST', 'sync/new_password', ['username' => 'manager', 'password' => 'my-own-password', 'new_password' => 'another-password']);
        $this->assertSame([409, 'not_due', "Your password doesn't need to be replaced. Sign in with it."], [$status, $r['error'] ?? null, $r['message'] ?? null]);
        [$status, $r] = $signed($device, 'POST', 'sync/signin', ['username' => 'manager', 'password' => 'my-own-password']);
        $this->assertSame(200, $status, json_encode($r));
        [$status] = $signed($device, 'POST', 'sync/signin', ['username' => 'manager', 'password' => 'manager-password']);
        $this->assertSame(401, $status, 'the old password refused');
    }
}

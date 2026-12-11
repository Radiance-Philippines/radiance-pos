<?php
use PHPUnit\Framework\TestCase;
use Radiance\Google;

/*
 * Signing in with Google through the real app (migrations/0048, core/Google, core/GoogleLinks; radiance-pos-apps
 * docs/GOOGLE-SIGNIN.md §3; owner, 2026-11-09, his answers), with a stand-in Google beside the shop
 * (tests/fixtures/google_stub.php: its token endpoint and its keys; the keys file's local_endpoints, ENV=local only):
 *   - the owner links Google in Profile (the password asked again), marks this browser as his own device, signs out
 *     and signs in with Google: the round's state through the site root's /oauth/google, the code traded with PKCE;
 *   - the refusals: not an own device, an account no one here has (logged as sub#<hash>, never the email), another
 *     round's nonce, a state that isn't the round's, the return used twice, Google's "cancelled", an account someone
 *     else here has; the bouncer answers anything but a shop's state with Not found;
 *   - an owner unlinks someone in Office > Employees (masked there): their Google session ends, their password one stays;
 *   - a forgotten password set again after a Google sign-in: the rules, the other sessions end, they and the owner told;
 *   - the shop's switch: off ends Google's sessions and hides the button; only Radiance support saves it;
 *   - 10 rounds from one address in 10 minutes, then it waits.
 */
require_once __DIR__ . '/../tools/new-shop.php';
require_once __DIR__ . '/fixtures/google_fake.php';
require_once __DIR__ . '/fixtures/support_pass.php';

final class GoogleHttpTest extends TestCase
{
    private static ?array $server = null;
    private static ?array $stub = null;
    private static string $slug = '';
    private static string $dir = '';
    private static string $stub_dir = '';
    private static int $port = 0;
    private static int $stub_port = 0;
    private static string $repo = '';
    private static string $secret = '';
    private static ?OpenSSLAsymmetricKey $key = null;

    public static function setUpBeforeClass(): void
    {
        if (!function_exists('proc_open') || !function_exists('curl_init')) {
            return;
        }
        self::$repo = dirname(__DIR__);
        self::$slug = 'rpos-google-test-' . bin2hex(random_bytes(3));
        self::$dir = self::$repo . '/dev/tenants/' . self::$slug;
        self::$port = self::free_port();
        self::$stub_port = self::free_port();
        $p = proc_open([PHP_BINARY, self::$repo . '/dev/sync-e2e.php', 'make-shop', self::$slug, (string) self::$port], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        TestCase::assertSame(0, proc_close($p), $err);
        self::$key = rpos_test_google_key();
        self::$stub_dir = sys_get_temp_dir() . '/rpos-google-stub-' . bin2hex(random_bytes(4));
        mkdir(self::$stub_dir, 0700, true);
        file_put_contents(self::$stub_dir . '/jwks.json', (string) json_encode(rpos_test_google_jwks(self::$key)));
        file_put_contents(self::$dir . '/google-oauth.json', (string) json_encode(rpos_test_google_keys('http://127.0.0.1:' . self::$stub_port)));
        // and the shop's ENCRYPTION_KEY (the own-device mark is signed with it; the test shop maker writes none)
        file_put_contents(self::$dir . '/.env', 'GOOGLE_KEYS=' . self::$dir . "/google-oauth.json\nENCRYPTION_KEY=" . bin2hex(random_bytes(32)) . "\n", FILE_APPEND);
        self::$secret = rpos_test_support_key(self::$dir);
        $null = [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']];
        self::$stub = [proc_open([PHP_BINARY, '-S', '127.0.0.1:' . self::$stub_port, self::$repo . '/tests/fixtures/google_stub.php'], $null, $pipes, null, ['GOOGLE_STUB_DIR' => self::$stub_dir] + getenv()), $pipes];
        self::$server = [proc_open([PHP_BINARY, '-S', '127.0.0.1:' . self::$port, self::$repo . '/dev/router.php'], $null, $pipes), $pipes];
        foreach ([self::$port, self::$stub_port] as $port) {
            for ($i = 0; $i < 100; $i++) {
                $probe = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
                if ($probe) {
                    fclose($probe);
                    break;
                }
                usleep(50000);
            }
        }
    }

    public static function tearDownAfterClass(): void
    {
        foreach ([self::$server, self::$stub] as $proc) {
            if ($proc !== null) {
                proc_terminate($proc[0]);
                proc_close($proc[0]);
            }
        }
        foreach ([self::$dir, self::$stub_dir] as $dir) {
            if ($dir !== '' && is_dir($dir)) {
                $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
                foreach ($it as $f) {
                    $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
                }
                rmdir($dir);
            }
        }
        foreach (glob(sys_get_temp_dir() . '/rpos-google-jar-*') ?: [] as $jar) {
            @unlink($jar);
        }
    }

    protected function setUp(): void
    {
        if (self::$server === null) {
            $this->markTestSkipped('needs proc_open and curl');
        }
        // every test from the switch on and no tries counted
        self::pdo()->exec("DELETE FROM app_config WHERE key = 'google_signin'");
        foreach (glob(self::$dir . '/google-tries/*') ?: [] as $f) {
            unlink($f);
        }
    }

    private static function free_port(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);

        return $port;
    }

    private static function pdo(): PDO
    {
        return new PDO('sqlite:' . self::$dir . '/pos.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    }

    /**
     * A request ($path from the site root when it starts with "/", else inside the shop), never following a redirect
     * @return array{0: int, 1: array<string, string>, 2: string} [status, headers, body]
     */
    private static function request(string $jar, string $method, string $path, ?array $body = null, array $headers = []): array
    {
        $got = [];
        $ch = curl_init('http://127.0.0.1:' . self::$port . ($path[0] === '/' ? $path : '/' . self::$slug . '/' . $path));
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers, CURLOPT_HEADERFUNCTION => static function ($ch, string $h) use (&$got): int {
                $p = strpos($h, ':');
                if ($p !== false) {
                    $name = strtolower(trim(substr($h, 0, $p)));
                    $got[$name] = isset($got[$name]) && $name === 'set-cookie' ? $got[$name] . "\n" . trim(substr($h, $p + 1)) : trim(substr($h, $p + 1));
                }

                return strlen($h);
            }] + ($body !== null ? [CURLOPT_POSTFIELDS => http_build_query($body)] : []));
        $out = (string) curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        unset($ch);

        return [$status, $got, $out];
    }

    private static function jar(): string
    {
        return sys_get_temp_dir() . '/rpos-google-jar-' . bin2hex(random_bytes(4));
    }

    /** A browser marked as its person's own device (the cookie Profile sets), no one signed in */
    private static function own_jar(): string
    {
        $jar = self::jar();
        // the mark signed with the shop's ENCRYPTION_KEY, as Profile sets it (Google::own_value)
        preg_match('/^ENCRYPTION_KEY=(.*)$/m', (string) file_get_contents(self::$dir . '/.env'), $m);
        $value = (function (string $key): string {
            $own = 'rpos_own_' . preg_replace('/[^a-z0-9]/', '', self::$slug);
            $mark = bin2hex(random_bytes(16));

            return $mark . '.' . rtrim(strtr(base64_encode(hash_hmac('sha256', $own . '|' . $mark, hash_hkdf('sha256', $key, 32, 'radiance-pos own device'), true)), '+/', '-_'), '=');
        })(trim($m[1] ?? ''));
        file_put_contents($jar, "127.0.0.1\tFALSE\t/" . self::$slug . "/\tFALSE\t0\trpos_own_" . preg_replace('/[^a-z0-9]/', '', self::$slug) . "\t" . $value . "\n");

        return $jar;
    }

    /** Signed in with the password in $jar (a new one by default): [jar, the session's token] */
    private static function sign_in(string $username, string $password, ?string $jar = null): array
    {
        $jar ??= self::jar();
        [, , $page] = self::request($jar, 'GET', 'login');
        preg_match('/name="csrf_token" value="([0-9a-f]+)"/', $page, $m);
        [$status] = self::request($jar, 'POST', 'login/submit', ['username' => $username, 'password' => $password, 'csrf_token' => $m[1] ?? '']);
        TestCase::assertSame(302, $status, 'signed in as ' . $username);

        return [$jar, self::token($jar)];
    }

    private static function token(string $jar): string
    {
        [, , $page] = self::request($jar, 'GET', 'home');
        preg_match('/<meta name="csrf-token" content="([0-9a-f]+)"/', $page, $m);

        return $m[1] ?? '';
    }

    private static function signed_in(string $jar): bool
    {
        return self::request($jar, 'GET', 'home')[0] === 200;
    }

    /** The sign-in page's message once (the next page after a refusal) */
    private static function flash(string $jar): string
    {
        [, , $page] = self::request($jar, 'GET', 'login');

        return preg_match('/<div class="error">([^<]*)<\/div>/', $page, $m) === 1 ? html_entity_decode($m[1], ENT_QUOTES) : '';
    }

    /** The query Google's address carries (the stand-in's /auth) */
    private static function google_query(string $location): array
    {
        TestCase::assertStringStartsWith('http://127.0.0.1:' . self::$stub_port . '/auth?', $location, 'off to Google');
        parse_str((string) parse_url($location, PHP_URL_QUERY), $q);

        return $q;
    }

    /** A round from the sign-in page: Google's query */
    private static function round(string $jar, string $path = 'login/google'): array
    {
        [$status, $headers] = self::request($jar, 'GET', $path);
        TestCase::assertSame(303, $status, $path);

        return self::google_query($headers['location'] ?? '');
    }

    /**
     * Google answers the round: its next id_token (for the round's nonce, unless the claims say otherwise), then the
     * browser through the site root's /oauth/google to the shop's return; [status, headers] of the return
     */
    private static function answer(string $jar, array $q, array $claims, array $extra = ['code' => '4/test-code']): array
    {
        file_put_contents(self::$stub_dir . '/next-id-token', rpos_test_google_token(self::$key, $claims + ['nonce' => $q['nonce'] ?? '']));
        [$status, $headers, $body] = self::request($jar, 'GET', '/oauth/google?' . http_build_query(['state' => $q['state'] ?? ''] + $extra));
        TestCase::assertSame(303, $status, 'the bouncer: ' . $body);
        $to = (string) ($headers['location'] ?? '');
        TestCase::assertStringStartsWith('/' . self::$slug . '/login/google_return?', $to);
        [$status, $headers] = self::request($jar, 'GET', $to);
        @unlink(self::$stub_dir . '/next-id-token');

        return [$status, $headers];
    }

    /** The refused returns counted so far forgotten (5 in 10 minutes from one address and it waits) */
    private static function forget_tries(): void
    {
        foreach (glob(self::$dir . '/google-tries/*') ?: [] as $f) {
            unlink($f);
        }
    }

    private static function activity(string $action): array
    {
        return array_column(self::pdo()->query("SELECT summary FROM rpos_activity WHERE action = '" . $action . "' ORDER BY activity_id")->fetchAll(), 'summary');
    }

    /** The owner links "g-owner" in Profile and marks his browser: [jar, token] */
    private static function owner_linked(): array
    {
        [$owner, $token] = self::sign_in('manager', 'manager-password');
        self::request($owner, 'POST', 'home/own_device', ['on' => '1'], ['HX-Request: true', 'X-CSRF-Token: ' . $token]);
        if ((int) self::pdo()->query("SELECT COUNT(*) FROM rpos_person_google WHERE person_id = 2 AND removed_at IS NULL")->fetchColumn() === 0) {
            [, $headers] = self::request($owner, 'POST', 'home/google_link', ['password' => 'manager-password'], ['HX-Request: true', 'X-CSRF-Token: ' . $token]);
            self::answer($owner, self::google_query($headers['hx-redirect'] ?? ''), ['sub' => 'g-owner', 'email' => 'olivia.owner@gmail.com']);
        }

        return [$owner, $token];
    }

    public function test_the_owner_links_google_then_signs_in_with_it(): void
    {
        [$owner, $token] = self::sign_in('manager', 'manager-password');
        [, , $profile] = self::request($owner, 'GET', 'home/profile', null, ['HX-Request: true']);
        $this->assertStringContainsString('data-rpos-google-link', $profile, 'Profile offers Google (the keys, the switch on)');
        $this->assertStringContainsString('ID and email to sign you in', $profile, 'the privacy line');
        // this browser marked as his own device: a cookie for this shop, a year
        [$status, $headers, $block] = self::request($owner, 'POST', 'home/own_device', ['on' => '1'], ['HX-Request: true', 'X-CSRF-Token: ' . $token]);
        $this->assertSame(200, $status);
        $this->assertMatchesRegularExpression('/rpos_own_' . preg_replace('/[^a-z0-9]/', '', self::$slug) . '=[0-9a-f]{32}\.[A-Za-z0-9_-]{43}/', $headers['set-cookie'] ?? '', 'a signed mark, not "1"');
        $this->assertStringContainsString('path=/' . self::$slug . '/', strtolower($headers['set-cookie'] ?? ''));
        $this->assertMatchesRegularExpression('/data-rpos-google-own checked|checked[^>]*data-rpos-google-own/', $block);
        // the password again first
        [$status, , $block] = self::request($owner, 'POST', 'home/google_link', ['password' => 'not-it'], ['HX-Request: true', 'X-CSRF-Token: ' . $token]);
        $this->assertSame(200, $status);
        $this->assertStringContainsString("That isn't your password", html_entity_decode($block, ENT_QUOTES));
        [$status, $headers] = self::request($owner, 'POST', 'home/google_link', ['password' => 'manager-password'], ['HX-Request: true', 'X-CSRF-Token: ' . $token]);
        $this->assertSame(200, $status);
        $q = self::google_query($headers['hx-redirect'] ?? '');
        $this->assertSame([RPOS_TEST_GOOGLE_CLIENT, 'http://127.0.0.1:' . self::$port . '/oauth/google', 'select_account', 'S256'], [$q['client_id'], $q['redirect_uri'], $q['prompt'], $q['code_challenge_method']]);
        $this->assertStringStartsWith(self::$slug . '.', $q['state']);
        @unlink(self::$stub_dir . '/token-requests.json');
        self::answer($owner, $q, ['sub' => 'g-owner', 'email' => 'Olivia.Owner@gmail.com']);
        $link = self::pdo()->query('SELECT person_id, sub, email, via FROM rpos_person_google WHERE removed_at IS NULL')->fetchAll();
        $this->assertSame([['person_id' => 2, 'sub' => 'g-owner', 'email' => 'olivia.owner@gmail.com', 'via' => 'web']], $link);
        // the code was traded with the secret and the round's verifier
        $traded = json_decode((string) file_get_contents(self::$stub_dir . '/token-requests.json'), true);
        $this->assertCount(1, $traded);
        $this->assertSame(['4/test-code', RPOS_TEST_GOOGLE_CLIENT, RPOS_TEST_GOOGLE_SECRET, 'http://127.0.0.1:' . self::$port . '/oauth/google', 'authorization_code'],
            [$traded[0]['code'], $traded[0]['client_id'], $traded[0]['client_secret'], $traded[0]['redirect_uri'], $traded[0]['grant_type']]);
        $this->assertSame($q['code_challenge'], Google::pkce($traded[0]['code_verifier']), 'PKCE: the verifier answers the challenge');
        [, , $home] = self::request($owner, 'GET', 'home');
        $this->assertStringContainsString('Google account linked', $home, 'the toast on the page after');
        $this->assertSame(['manager · ol•••@gmail.com · web'], self::activity('google.linked'));

        // signed out, then in with Google
        self::request($owner, 'POST', 'login/logout', ['csrf_token' => $token]);
        $this->assertFalse(self::signed_in($owner));
        [, , $page] = self::request($owner, 'GET', 'login');
        $this->assertStringContainsString('data-rpos-google-use', $page, 'his own device: the button');
        $this->assertStringContainsString('data-rpos-google-forgot', $page);
        $q = self::round($owner);
        $this->assertSame('', $q['login_hint'] ?? '');
        [, $headers] = self::answer($owner, $q, ['sub' => 'g-owner', 'email' => 'olivia.owner@gmail.com']);
        $this->assertSame('http://127.0.0.1:' . self::$port . '/' . self::$slug . '/', $headers['location'] ?? '');
        $this->assertTrue(self::signed_in($owner), 'signed in with Google');
        $this->assertContains('manager · Google', self::activity('auth.sign_in'));
        $this->assertNotNull(self::pdo()->query("SELECT last_used_at FROM rpos_person_google WHERE person_id = 2 AND removed_at IS NULL")->fetchColumn());
    }

    public function test_every_refusal_and_the_bouncer(): void
    {
        self::owner_linked();
        // a browser not marked as anyone's own device: no button, and the round refused
        $plain = self::jar();
        [, , $page] = self::request($plain, 'GET', 'login');
        $this->assertStringNotContainsString('data-rpos-google-use', $page);
        [$status, $headers] = self::request($plain, 'GET', 'login/google');
        $this->assertSame(302, $status);
        $this->assertStringContainsString('own device', self::flash($plain));

        $jar = self::own_jar();
        // an account no one here has: refused, logged by its hash, never its email
        self::answer($jar, self::round($jar), ['sub' => 'g-stranger', 'email' => 'stranger@gmail.com']);
        $this->assertFalse(self::signed_in($jar));
        $this->assertStringContainsString("isn't linked to anyone in Sync Test Pharmacy", self::flash($jar));
        $refused = implode("\n", self::activity('google.refused'));
        $this->assertStringContainsString('not linked · sub#' . substr(hash('sha256', 'g-stranger'), 0, 8), $refused);
        $this->assertStringNotContainsString('stranger@gmail.com', $refused);
        // another round's nonce
        self::answer($jar, self::round($jar), ['sub' => 'g-owner', 'nonce' => 'another-round']);
        $this->assertFalse(self::signed_in($jar));
        $this->assertStringContainsString("didn't work", self::flash($jar));
        $this->assertStringContainsString('signin · check: nonce', implode("\n", self::activity('google.refused')));
        // a state that isn't the round's
        $q = self::round($jar);
        self::answer($jar, ['state' => self::$slug . '.not-the-round'] + $q, ['sub' => 'g-owner']);
        $this->assertFalse(self::signed_in($jar));
        $this->assertStringContainsString('signin · state', implode("\n", self::activity('google.refused')));
        // the return used twice: the round is gone after the first
        $q = self::round($jar);
        self::answer($jar, $q, ['sub' => 'g-stranger']);
        self::answer($jar, $q, ['sub' => 'g-owner']);
        $this->assertFalse(self::signed_in($jar), 'a return is good once');
        // five refused from this address: the next return waits, whatever it brings
        $q = self::round($jar);
        self::answer($jar, $q, ['sub' => 'g-owner']);
        $this->assertFalse(self::signed_in($jar));
        $this->assertStringContainsString('Wait 10 minutes', self::flash($jar));
        self::forget_tries();
        // the person said no on Google's page
        $q = self::round($jar);
        self::answer($jar, $q, [], ['error' => 'access_denied']);
        $this->assertStringContainsString('was cancelled', self::flash($jar));
        // the bouncer: only a shop's state
        $this->assertSame(404, self::request($jar, 'GET', '/oauth/google?state=no-such-shop.abc&code=x')[0]);
        $this->assertSame(404, self::request($jar, 'GET', '/oauth/google?code=x')[0]);
        $this->assertSame(404, self::request($jar, 'GET', '/oauth/google?state=..%2Fetc.x')[0]);
        // someone else here has that account
        [$carla, $token] = self::sign_in('carla', 'cashier-password');
        [, $headers] = self::request($carla, 'POST', 'home/google_link', ['password' => 'cashier-password'], ['HX-Request: true', 'X-CSRF-Token: ' . $token]);
        self::answer($carla, self::google_query($headers['hx-redirect'] ?? ''), ['sub' => 'g-owner']);
        [, , $home] = self::request($carla, 'GET', 'home');
        $this->assertStringContainsString('already linked to someone here', html_entity_decode($home, ENT_QUOTES));
        $this->assertSame(0, (int) self::pdo()->query('SELECT COUNT(*) FROM rpos_person_google WHERE person_id = 3')->fetchColumn());
    }

    public function test_an_owner_unlinks_someone_and_their_google_session_ends(): void
    {
        [$owner, $owner_token] = self::owner_linked();
        [$carla, $token] = self::sign_in('carla', 'cashier-password');
        [, $headers] = self::request($carla, 'POST', 'home/google_link', ['password' => 'cashier-password'], ['HX-Request: true', 'X-CSRF-Token: ' . $token]);
        self::answer($carla, self::google_query($headers['hx-redirect'] ?? ''), ['sub' => 'g-carla', 'email' => 'carla.cruz@gmail.com']);
        $google = self::own_jar();
        self::answer($google, self::round($google), ['sub' => 'g-carla', 'email' => 'carla.cruz@gmail.com']);
        $this->assertTrue(self::signed_in($google));
        // Office > Employees: masked, with Unlink
        [, , $form] = self::request($owner, 'GET', 'employees/view/3', null, ['HX-Request: true']);
        $this->assertStringContainsString('data-rpos-employee-google-linked', $form);
        $this->assertStringContainsString('ca•••@gmail.com', $form);
        $this->assertStringNotContainsString('carla.cruz@gmail.com', $form, 'the whole email is hers alone');
        [$status, , $block] = self::request($owner, 'POST', 'employees/google_unlink/3', [], ['HX-Request: true', 'X-CSRF-Token: ' . $owner_token]);
        $this->assertSame(200, $status);
        $this->assertStringContainsString('data-rpos-employee-google-none', $block);
        $this->assertSame('owner', self::pdo()->query('SELECT removed_why FROM rpos_person_google WHERE person_id = 3')->fetchColumn());
        $this->assertFalse(self::signed_in($google), 'her Google session ends with the link');
        $this->assertStringContainsString('your Google account was unlinked', self::flash($google));
        $this->assertTrue(self::signed_in($carla), 'her password session goes on');
        $this->assertContains('unlinked', self::activity('google.session_ended'));
    }

    public function test_a_forgotten_password_set_again_after_a_google_sign_in(): void
    {
        self::owner_linked();
        [$carla, $token] = self::sign_in('carla', 'cashier-password');
        self::pdo()->exec("UPDATE rpos_person_google SET removed_at = '2026-11-10 08:00:00', removed_why = 'self' WHERE person_id = 3 AND removed_at IS NULL");
        [, $headers] = self::request($carla, 'POST', 'home/google_link', ['password' => 'cashier-password'], ['HX-Request: true', 'X-CSRF-Token: ' . $token]);
        self::answer($carla, self::google_query($headers['hx-redirect'] ?? ''), ['sub' => 'g-carla-2', 'email' => 'carla.cruz@gmail.com']);
        $this->assertTrue(self::signed_in($carla));
        // without a fresh Google sign-in there is no page
        $nobody = self::jar();
        $this->assertSame(302, self::request($nobody, 'GET', 'login/google_password')[0]);
        $this->assertStringContainsString('took too long', self::flash($nobody));

        $own = self::own_jar();
        [, $headers] = self::answer($own, self::round($own, 'login/google?for=reset'), ['sub' => 'g-carla-2', 'email' => 'carla.cruz@gmail.com']);
        $this->assertStringEndsWith('/login/google_password', $headers['location'] ?? '');
        $this->assertFalse(self::signed_in($own), 'not signed in until the new password is saved');
        [$status, , $page] = self::request($own, 'GET', 'login/google_password');
        $this->assertSame(200, $status);
        $this->assertStringContainsString('Carla Cruz', $page);
        preg_match('/name="csrf_token" value="([0-9a-f]+)"/', $page, $m);
        $post = static fn (string $a, string $b): array => self::request($own, 'POST', 'login/google_password', ['password' => $a, 'repeat_password' => $b, 'csrf_token' => $m[1] ?? '']);
        $this->assertStringContainsString('8', html_entity_decode($post('short', 'short')[2], ENT_QUOTES), 'the password\'s own rules');
        $this->assertSame(200, $post('brand-new-pass-1', 'brand-new-pass-2')[0]);
        $this->assertSame(200, $post('cashier-password', 'cashier-password')[0], 'not the one it was');
        [$status, $headers] = $post('brand-new-pass-1', 'brand-new-pass-1');
        $this->assertSame(302, $status);
        $this->assertTrue(self::signed_in($own), 'signed in with the new password set');
        $this->assertTrue(password_verify('brand-new-pass-1', (string) self::pdo()->query('SELECT password FROM employees WHERE person_id = 3')->fetchColumn()));
        $this->assertFalse(self::signed_in($carla), 'her other session ends');
        $this->assertStringContainsString('your password was set again', self::flash($carla));
        $this->assertCount(1, self::activity('google.password_reset'));
        $notice = self::pdo()->query("SELECT notice_id, category FROM notices WHERE title LIKE '%Password set again through Google%'")->fetchAll();
        $this->assertCount(1, $notice);
        $this->assertSame('WARNING', $notice[0]['category']);
        $told = array_map('intval', array_column(self::pdo()->query('SELECT person_id FROM notice_persons WHERE notice_id = ' . (int) $notice[0]['notice_id'] . ' ORDER BY person_id')->fetchAll(), 'person_id'));
        $this->assertSame([2, 3], $told, 'she and the owner are told');
        // the page is once
        $this->assertSame(302, self::request($own, 'GET', 'login/google_password')[0]);
        self::sign_in('carla', 'brand-new-pass-1');
    }

    public function test_the_shop_s_switch_and_only_radiance_support_saves_it(): void
    {
        [$owner, $token] = self::owner_linked();
        $own = self::own_jar();
        self::answer($own, self::round($own), ['sub' => 'g-owner']);
        $this->assertTrue(self::signed_in($own));
        // the owner sees the switch but may not save it (Settings are the system user's)
        [, , $tab] = self::request($owner, 'GET', 'config/tab/integrations', null, ['HX-Request: true']);
        $this->assertStringContainsString('id="rpos-config-google"', $tab);
        $this->assertMatchesRegularExpression('/id="google_signin"[^>]*checked disabled/', $tab);
        $this->assertSame(403, self::request($owner, 'POST', 'config/save_google', ['google_signin' => ''], ['HX-Request: true', 'X-CSRF-Token: ' . $token])[0]);
        // Radiance support turns it off: Google's session ends, the button goes, a round is refused
        $support = self::jar();
        $this->assertSame(302, rpos_test_support_sign_in(self::$port, self::$slug, $support, self::$secret));
        $support_token = self::token($support);
        [$status] = self::request($support, 'POST', 'config/save_google', ['google_signin' => ''], ['HX-Request: true', 'X-CSRF-Token: ' . $support_token]);
        $this->assertSame(200, $status);
        $this->assertSame('0', self::pdo()->query("SELECT value FROM app_config WHERE key = 'google_signin'")->fetchColumn());
        $this->assertFalse(self::signed_in($own));
        $this->assertStringContainsString('Google sign-in was turned off', self::flash($own));
        [, , $page] = self::request($own, 'GET', 'login');
        $this->assertStringNotContainsString('data-rpos-google-use', $page);
        $this->assertSame(302, self::request($own, 'GET', 'login/google')[0]);
        $this->assertStringContainsString('off for this shop', self::flash($own));
        $this->assertTrue(self::signed_in($owner), 'a password session goes on');
        [, , $profile] = self::request($owner, 'GET', 'home/profile', null, ['HX-Request: true']);
        $this->assertStringNotContainsString('data-rpos-google', $profile, 'no Profile block while off');
        $this->assertSame(1, (int) self::pdo()->query('SELECT COUNT(*) FROM rpos_person_google WHERE person_id = 2 AND removed_at IS NULL')->fetchColumn(), 'the links stay');
        [$status] = self::request($support, 'POST', 'config/save_google', ['google_signin' => '1'], ['HX-Request: true', 'X-CSRF-Token: ' . $support_token]);
        $this->assertSame(200, $status);
        $this->assertSame('1', self::pdo()->query("SELECT value FROM app_config WHERE key = 'google_signin'")->fetchColumn());
    }

    public function test_ten_rounds_from_one_address_then_it_waits(): void
    {
        $jar = self::own_jar();
        for ($i = 0; $i < Google::ROUNDS; $i++) {
            self::round($jar);
        }
        [$status] = self::request($jar, 'GET', 'login/google');
        $this->assertSame(302, $status, 'the 11th in 10 minutes');
        $this->assertStringContainsString('Wait 10 minutes', self::flash($jar));
    }
}

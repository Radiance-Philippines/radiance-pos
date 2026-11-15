<?php
use PHPUnit\Framework\TestCase;

/*
 * A shop's admin still on the password the shop was made with is asked for their own after signing in, never held for it,
 * through the real app (owner, 2026-11-10; #331, owner 2026-11-12: "Modal + Remind me later"; core/NewPassword,
 * modules/login, modules/templates, modules/sync):
 *   - the web: signed in, every page opens (the Register too) and every whole page shows the modal, never a page swap or
 *     an htmx answer; a wrong current password changes nothing; a short, mismatched or unchanged new one is refused in
 *     Profile's words, in the modal and on the plain page; "Remind me later" hides it for the session, a new sign-in shows
 *     it again and the shop file still asks; sign-out stays; saved, the new password works and the old one doesn't,
 *     nothing is asked any more and the activity log says so (never the password); a password set in Profile ends it too;
 *   - the apps: sync/signin of someone asked is 200 with a token and new_password_due true (the right password counted as
 *     passed); so is a passkey sign-in; anyone else's is new_password_due false; sync/new_password answers 401, 422, 200
 *     with a token (the one before ended) and 409 not_due, as before.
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


    /** The modal's own markup on a whole page (modules/login/views/new_password_modal.php) */
    private const MODAL = '<dialog id="rpos-new-password"';

    /** The toast's words as the layout writes them into its script (modules/templates) */
    private static function toast(string $words): string
    {
        return (string) json_encode($words, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    }

    public function test_the_web_signs_in_and_asks_in_a_modal(): void
    {
        $jar = self::sign_in('manager', 'manager-password');
        // every page opens (#331: never held for it); every whole page shows the modal, the Register too
        foreach (['', 'home', 'sales'] as $path) {
            [$status, $page, $head] = self::request($jar, 'GET', $path);
            $this->assertSame([200, null], [$status, $head['location'] ?? null], $path);
            $this->assertSame(1, substr_count($page, self::MODAL), $path);
        }
        // a page swap and an htmx answer never bring it (it sits outside #rpos-page); they are not held either
        [$status, $swapped] = self::request($jar, 'GET', 'items', null, ['X-Rpos-Boost: 1']);
        $this->assertSame(200, $status);
        $this->assertStringContainsString('<div id="rpos-page"', $swapped);
        $this->assertStringNotContainsString(self::MODAL, $swapped, 'a swap');
        [$status, $part] = self::request($jar, 'GET', 'home/profile', null, ['HX-Request: true']);
        $this->assertSame(200, $status, 'Profile opens');
        $this->assertStringNotContainsString(self::MODAL, $part, 'an htmx answer');
        // the modal: why, the current password, the new one twice, Save, "Remind me later", signing out; outside the page
        [, $page] = self::request($jar, 'GET', 'sales');
        $this->assertGreaterThan(strpos($page, '<div id="rpos-page"'), strpos($page, self::MODAL));
        $this->assertGreaterThan(strpos($page, 'id="footer"'), strpos($page, self::MODAL), 'after the page and the footer, outside what a swap replaces');
        $this->assertMatchesRegularExpression('/Signed in as [^<]+\. The password given when this shop was made should be replaced\. Choose one only you know\./', $page);
        foreach (['current_password', 'password', 'repeat_password'] as $field) {
            $this->assertStringContainsString('name="' . $field . '" type="password"', $page);
        }
        $this->assertStringContainsString('action="' . self::url('login/new_password') . '"', $page);
        $this->assertStringContainsString('<input type="hidden" name="from" value="modal">', $page);
        $this->assertStringContainsString('<input type="hidden" name="back" value="sales">', $page);
        $this->assertStringContainsString('action="' . self::url('login/new_password_later') . '"', $page);
        $this->assertMatchesRegularExpression('#<button class="tw-btn tw-btn-default rpos-np-later" type="submit" form="rpos-np-later"[^>]*><span class="glyphicon glyphicon-time rpos-icon" aria-hidden="true"></span>Remind me later</button>#', $page, 'its leading icon');
        $this->assertSame(3, preg_match_all('#<button class="tw-btn #', $page), 'Save, Remind me later and Dont ask me again: three buttons');
        $this->assertStringContainsString('action="' . self::url('login/new_password_decline') . '"', $page);
        $this->assertMatchesRegularExpression('#<button class="tw-btn tw-btn-default rpos-np-decline" type="submit" form="rpos-np-decline"[^>]*><span class="glyphicon glyphicon-ban rpos-icon" aria-hidden="true"></span>Don\'t ask me again</button>#', str_replace('&#039;', "'", $page), 'its leading icon, after Remind me later');
        $this->assertGreaterThan(strpos($page, 'rpos-np-later" type'), strpos($page, 'rpos-np-decline" type'));
        $this->assertMatchesRegularExpression('#<button class="tw-btn tw-btn-primary rpos-np-save" type="submit"><span class="glyphicon glyphicon-save rpos-icon" aria-hidden="true"></span>Save</button>#', $page);
        $this->assertMatchesRegularExpression('#data-rpos-new-password-out>\s*<input type="hidden" name="csrf_token"[^>]+>\s*<button class="rpos-np-out-btn" type="submit"><span class="glyphicon glyphicon-log-out rpos-icon"#', $page, 'signing out stays');
        $this->assertStringContainsString('href="' . self::url('login/new_password') . '"', $page, 'no script: the plain page');
        $token = self::token($page);
        [$status] = self::request($jar, 'POST', 'login/new_password', ['from' => 'modal', 'current_password' => 'manager-password', 'password' => 'my-own-password', 'repeat_password' => 'my-own-password']);
        $this->assertSame(403, $status, 'the CSRF token as every form');
        [$status] = self::request($jar, 'POST', 'login/new_password_later', ['back' => 'sales']);
        $this->assertSame(403, $status);

        // a wrong current password changes nothing, logged as a refused sign-in (never what was typed); back on its page
        // with the modal open again and what to fix, once
        $hash = (string) self::pdo()->query('SELECT password FROM employees WHERE person_id = 2')->fetchColumn();
        [$status, , $head] = self::request($jar, 'POST', 'login/new_password', ['from' => 'modal', 'back' => 'sales', 'current_password' => 'not-it', 'password' => 'my-own-password', 'repeat_password' => 'my-own-password', 'csrf_token' => $token]);
        $this->assertSame([302, self::url('sales')], [$status, $head['location'] ?? null]);
        [$status, $page] = self::request($jar, 'GET', 'sales');
        $this->assertSame(200, $status);
        $this->assertStringContainsString(self::MODAL, $page);
        $this->assertMatchesRegularExpression('#data-rpos-new-password-error><span class="glyphicon glyphicon-circle-alert rpos-icon" aria-hidden="true"></span><span>' . preg_quote(htmlspecialchars("The password now isn't right.", ENT_QUOTES), '#') . '</span>#', $page);
        [, $page] = self::request($jar, 'GET', 'sales');
        $this->assertStringContainsString(self::MODAL, $page);
        $this->assertStringNotContainsString('data-rpos-new-password-error', $page, 'what to fix is said once');
        $this->assertSame($hash, (string) self::pdo()->query('SELECT password FROM employees WHERE person_id = 2')->fetchColumn());
        $this->assertTrue(self::asked());
        $this->assertSame('manager · new password: the current one was wrong', (string) self::pdo()->query("SELECT summary FROM rpos_activity WHERE action = 'auth.failed' ORDER BY activity_id DESC LIMIT 1")->fetchColumn());
        // Profile's rules, in its words: in the modal, and on the plain page (login/new_password, its own card)
        foreach ([
            ['short', 'short', 'The password needs at least 8 characters.'],
            ['my-own-password', 'my-own-passwrod', "The two passwords aren't the same."],
            ['manager-password', 'manager-password', 'The new password has to be different from the one now.'],
            [str_repeat('x', 73), str_repeat('x', 73), 'Password must be at most 72 characters long.'],
        ] as [$new, $again, $words]) {
            [$status, , $head] = self::request($jar, 'POST', 'login/new_password', ['from' => 'modal', 'back' => 'home', 'current_password' => 'manager-password', 'password' => $new, 'repeat_password' => $again, 'csrf_token' => $token]);
            $this->assertSame([302, self::url('home')], [$status, $head['location'] ?? null], $words);
            [, $page] = self::request($jar, 'GET', 'home');
            $this->assertStringContainsString(htmlspecialchars($words, ENT_QUOTES), $page, $words);
            [$status, $page] = self::request($jar, 'POST', 'login/new_password', ['current_password' => 'manager-password', 'password' => $new, 'repeat_password' => $again, 'csrf_token' => $token]);
            $this->assertSame(200, $status, $words);
            $this->assertStringContainsString('data-rpos-new-password>', $page, 'the plain page');
            $this->assertStringContainsString(htmlspecialchars($words, ENT_QUOTES), $page);
        }
        $this->assertSame($hash, (string) self::pdo()->query('SELECT password FROM employees WHERE person_id = 2')->fetchColumn());
        // only a plain address of this shop to come back to, never the sign-in pages or another site
        foreach (['//example.com/x', 'https://example.com', 'login/logout', 'sso', '../x', 'sales?x=1'] as $back) {
            [$status, , $head] = self::request($jar, 'POST', 'login/new_password', ['from' => 'modal', 'back' => $back, 'current_password' => 'not-it', 'password' => 'my-own-password', 'repeat_password' => 'my-own-password', 'csrf_token' => $token]);
            $this->assertSame([302, self::url('')], [$status, $head['location'] ?? null], $back);
        }

        // "Remind me later": the modal gone for this session (the script's JSON, the toast's words), on every page; the shop
        // file still asks, and the plain page still opens
        [$status, $body, $head] = self::request($jar, 'POST', 'login/new_password_later', ['back' => 'sales', 'csrf_token' => $token], ['Accept: application/json']);
        $this->assertSame([200, 'application/json; charset=utf-8', ['ok' => true, 'message' => "We'll ask again at your next sign-in."]], [$status, $head['content-type'] ?? null, json_decode($body, true)]);
        foreach (['', 'home', 'sales'] as $path) {
            [$status, $page] = self::request($jar, 'GET', $path);
            $this->assertSame(200, $status, $path);
            $this->assertStringNotContainsString(self::MODAL, $page, $path);
        }
        $this->assertTrue(self::asked(), 'new_password_due stays');
        [$status, $page] = self::request($jar, 'GET', 'login/new_password');
        $this->assertSame(200, $status);
        $this->assertStringContainsString('data-rpos-new-password>', $page);

        // a new sign-in asks again; "Remind me later" without the script comes back to its page with the toast
        $other = self::sign_in('manager', 'manager-password');
        [, $page] = self::request($other, 'GET', 'items');
        $this->assertStringContainsString(self::MODAL, $page, 'the next sign-in shows it again');
        [$status, , $head] = self::request($other, 'POST', 'login/new_password_later', ['back' => 'items', 'csrf_token' => self::token($page)]);
        $this->assertSame([302, self::url('items')], [$status, $head['location'] ?? null]);
        [, $page] = self::request($other, 'GET', 'items');
        $this->assertStringNotContainsString(self::MODAL, $page);
        $this->assertStringContainsString(self::toast("We'll ask again at your next sign-in."), $page, 'the toast');
        $this->assertTrue(self::asked());

        // signing out of a session the modal is on
        $third = self::sign_in('manager', 'manager-password');
        [, $page] = self::request($third, 'GET', 'home');
        $this->assertStringContainsString(self::MODAL, $page);
        [$status, , $head] = self::request($third, 'POST', 'login/logout', ['csrf_token' => self::token($page)]);
        $this->assertSame([302, self::url('login')], [$status, $head['location'] ?? null]);
        [$status, , $head] = self::request($third, 'GET', 'home');
        $this->assertSame([302, self::url('login')], [$status, $head['location'] ?? null], 'signed out');

        // saved from the modal: a new session id, back on its page with the toast, nothing asked, the activity line
        $fourth = self::sign_in('manager', 'manager-password');
        [, $page] = self::request($fourth, 'GET', 'sales');
        $before = self::session_id($fourth);
        [$status, , $head] = self::request($fourth, 'POST', 'login/new_password', ['from' => 'modal', 'back' => 'sales', 'current_password' => 'manager-password', 'password' => 'my-own-password', 'repeat_password' => 'my-own-password', 'csrf_token' => self::token($page)]);
        $this->assertSame([302, self::url('sales')], [$status, $head['location'] ?? null]);
        $this->assertNotSame($before, self::session_id($fourth), 'a new session id');
        [$status, $page] = self::request($fourth, 'GET', 'sales');
        $this->assertSame(200, $status);
        $this->assertStringContainsString(self::toast('Your new password is saved.'), $page);
        $this->assertStringNotContainsString(self::MODAL, $page);
        $this->assertFalse(self::asked());
        $this->assertNotNull(self::pdo()->query('SELECT password_at FROM rpos_person_auth WHERE person_id = 2')->fetchColumn());
        $this->assertSame([2, 'manager · in place of the password the shop was made with · web'],
            array_values(self::pdo()->query("SELECT person_id, summary FROM rpos_activity WHERE action = 'auth.new_password' ORDER BY activity_id DESC LIMIT 1")->fetch(PDO::FETCH_NUM)));
        $this->assertSame(0, (int) self::pdo()->query("SELECT COUNT(*) FROM rpos_activity WHERE summary LIKE '%my-own-password%' OR summary LIKE '%manager-password%' OR after_json LIKE '%my-own-password%'")->fetchColumn(),
            'never a password in the log');
        [$status, , $head] = self::request($fourth, 'GET', 'login/new_password');
        $this->assertSame([302, self::url('')], [$status, $head['location'] ?? null], 'nothing to ask any more');

        // the new password signs in with no modal; the old one no more
        $again = self::sign_in('manager', 'my-own-password');
        [$status, $page] = self::request($again, 'GET', 'home');
        $this->assertSame(200, $status);
        $this->assertStringNotContainsString(self::MODAL, $page);
        $old = sys_get_temp_dir() . '/rpos-newpw-jar-' . bin2hex(random_bytes(4));
        [, $page] = self::request($old, 'GET', 'login');
        [$status, , $head] = self::request($old, 'POST', 'login/submit', ['username' => 'manager', 'password' => 'manager-password', 'csrf_token' => self::token($page)]);
        $this->assertSame([302, self::url('login')], [$status, $head['location'] ?? null], 'the old password refused');

        // the cashier was never asked
        [$status, $page] = self::request(self::sign_in('carla', 'cashier-password'), 'GET', 'home');
        $this->assertSame(200, $status);
        $this->assertStringNotContainsString(self::MODAL, $page);
    }

    public function test_dont_ask_me_again_in_the_modal_is_for_good(): void
    {
        $jar = self::sign_in('manager', 'manager-password');
        [, $page] = self::request($jar, 'GET', 'sales');
        $this->assertStringContainsString(self::MODAL, $page);
        $token = self::token($page);
        $hash = (string) self::pdo()->query('SELECT password FROM employees WHERE person_id = 2')->fetchColumn();
        [$status] = self::request($jar, 'POST', 'login/new_password_decline', ['back' => 'sales']);
        $this->assertSame(403, $status, 'the CSRF token as every form');
        $this->assertTrue(self::asked());
        // the script's JSON: the toast's words; the shop file stops asking; the password is unchanged
        [$status, $body, $head] = self::request($jar, 'POST', 'login/new_password_decline', ['back' => 'sales', 'csrf_token' => $token], ['Accept: application/json']);
        $this->assertSame([200, 'application/json; charset=utf-8', ['ok' => true, 'message' => "We won't ask again. Your password stays as it is."]], [$status, $head['content-type'] ?? null, json_decode($body, true)]);
        $this->assertFalse(self::asked());
        $this->assertNotNull(self::pdo()->query('SELECT new_password_declined FROM rpos_person_auth WHERE person_id = 2')->fetchColumn());
        $this->assertSame($hash, (string) self::pdo()->query('SELECT password FROM employees WHERE person_id = 2')->fetchColumn());
        $this->assertSame('manager · declined the new-password reminder · web', (string) self::pdo()->query("SELECT summary FROM rpos_activity WHERE action = 'auth.new_password_declined' ORDER BY activity_id DESC LIMIT 1")->fetchColumn());
        foreach (['', 'home', 'sales'] as $path) {
            [$status, $page] = self::request($jar, 'GET', $path);
            $this->assertSame(200, $status, $path);
            $this->assertStringNotContainsString(self::MODAL, $page, $path);
        }
        // the next sign-in does not bring it back, and the old password still signs in
        $other = self::sign_in('manager', 'manager-password');
        [, $page] = self::request($other, 'GET', 'items');
        $this->assertStringNotContainsString(self::MODAL, $page, 'never again');
        // without the script: back to its page with the toast (asked again by an admin first)
        $this->assertSame(['person_id' => 2, 'due' => true], self::cli(['admin-due', self::$slug]));
        $this->assertNull(self::pdo()->query('SELECT new_password_declined FROM rpos_person_auth WHERE person_id = 2')->fetchColumn(), 'an admin asking again ends it');
        $third = self::sign_in('manager', 'manager-password');
        [, $page] = self::request($third, 'GET', 'items');
        $this->assertStringContainsString(self::MODAL, $page, 'asked again');
        [$status, , $head] = self::request($third, 'POST', 'login/new_password_decline', ['back' => 'items', 'csrf_token' => self::token($page)]);
        $this->assertSame([302, self::url('items')], [$status, $head['location'] ?? null]);
        [, $page] = self::request($third, 'GET', 'items');
        $this->assertStringNotContainsString(self::MODAL, $page);
        $this->assertStringContainsString(self::toast("We won't ask again. Your password stays as it is."), $page, 'the toast');
        $this->assertFalse(self::asked());
    }

    public function test_a_password_set_in_profile_ends_the_modal(): void
    {
        $jar = self::sign_in('manager', 'manager-password');
        [, $page] = self::request($jar, 'GET', 'home');
        $this->assertStringContainsString(self::MODAL, $page);
        // Profile is not held (it was, under #297): its own save answers what is asked, and the modal is gone
        [$status] = self::request($jar, 'POST', 'home/save_password', ['current_password' => 'manager-password', 'password' => 'profile-password', 'repeat_password' => 'profile-password'],
            ['X-CSRF-Token: ' . self::token($page), 'HX-Request: true']);
        $this->assertSame(200, $status);
        $this->assertFalse(self::asked());
        [, $page] = self::request($jar, 'GET', 'home');
        $this->assertStringNotContainsString(self::MODAL, $page);
    }

    public function test_the_apps_sign_in_and_are_told_a_new_password_is_due(): void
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

        // nothing asked: new_password_due false, no message; with a passkey added on the device (their Profile there)
        self::pdo()->exec('UPDATE rpos_person_auth SET new_password_due = NULL WHERE person_id = 2');
        [$status, $r] = $signed($device, 'POST', 'sync/signin', ['username' => 'manager', 'password' => 'manager-password']);
        $this->assertSame(200, $status, json_encode($r));
        $this->assertFalse($r['new_password_due']);
        $this->assertArrayNotHasKey('new_password_message', $r);
        $old = '2.' . $r['person_token'];
        $phone = new PasskeyAuthenticator('127.0.0.1', 'http://127.0.0.1:' . self::$port);
        [, $o] = $signed($device, 'POST', 'sync/passkeys/options', ['password' => 'manager-password'], $old);
        $made = $phone->create($o['options']);
        [$status] = $signed($device, 'POST', 'sync/passkeys/add', ['challenge_id' => $o['challenge_id'], 'name' => 'S24',
            'credential' => ['id' => $made['id'], 'rawId' => $made['id'], 'type' => 'public-key', 'response' => ['clientDataJSON' => $made['clientDataJSON'], 'attestationObject' => $made['attestationObject']]]], $old);
        $this->assertSame(200, $status);
        $this->assertSame(['person_id' => 2, 'due' => true], self::cli(['admin-due', self::$slug]));

        // asked (#331): signin is 200 with a new token and new_password_due true, the shop's words; the right password
        // counted as passed; the token works (the app is used as ever) and the shop file still asks
        self::pdo()->exec('UPDATE rpos_devices SET signin_fails = 3, signin_fail_at = ' . time() . ' WHERE device_id = ' . $device);
        $minted = $token_hash();
        [$status, $r] = $signed($device, 'POST', 'sync/signin', ['username' => 'manager', 'password' => 'manager-password']);
        $this->assertSame(200, $status, json_encode($r));
        $this->assertSame([true, 2, 'manager', 'password', true, 'The password given when this shop was made should be replaced. Choose a new one only you know.'],
            [$r['ok'], $r['person_id'], $r['username'], $r['method'], $r['new_password_due'], $r['new_password_message']]);
        $this->assertSame(43, strlen($r['person_token']));
        $this->assertArrayNotHasKey('error', $r);
        $this->assertSame(0, $fails(), 'passed');
        $this->assertNotSame($minted, $token_hash(), 'a token, as anyone\'s sign-in');
        $due = '2.' . $r['person_token'];
        [$status] = $signed($device, 'GET', 'sync/passkeys', null, $due);
        $this->assertSame(200, $status, 'the token works');
        $this->assertTrue(self::asked());
        // the passkey sign-in too
        [, $c] = $signed($device, 'POST', 'sync/passkey/challenge', ['person_id' => 2]);
        $a = $phone->get($c['options']['challenge']);
        [$status, $r] = $signed($device, 'POST', 'sync/passkey/signin', ['challenge_id' => $c['challenge_id'],
            'credential' => ['id' => $a['id'], 'rawId' => $a['id'], 'type' => 'public-key', 'response' => ['clientDataJSON' => $a['clientDataJSON'], 'authenticatorData' => $a['authenticatorData'], 'signature' => $a['signature'], 'userHandle' => $o['options']['user']['id']]]]);
        $this->assertSame(200, $status, json_encode($r));
        $this->assertSame(['passkey', true, 43], [$r['method'], $r['new_password_due'], strlen($r['person_token'])]);
        $this->assertNotEmpty($r['new_password_message']);
        $due = '2.' . $r['person_token'];
        // the cashier, never asked
        [$status, $r] = $signed($device, 'POST', 'sync/signin', ['username' => 'carla', 'password' => 'cashier-password']);
        $this->assertSame([200, false, false], [$status, $r['new_password_due'], array_key_exists('new_password_message', $r)]);
        $minted = $token_hash();

        // sync/new_password, as before: a wrong password is signin's refusal, counted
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

        // "Don't ask me again" (#358): sync/new_password {action: decline} for the signed-in person (X-Rpos-Person), no password
        [$status, $r] = $signed($device, 'POST', 'sync/new_password', ['action' => 'decline']);
        $this->assertSame([401, 'person'], [$status, $r['error'] ?? null], 'a person signed in on this device');
        [$status, $r] = $signed($device, 'POST', 'sync/new_password', ['action' => 'decline'], '2.' . str_repeat('x', 43));
        $this->assertSame([401, 'person'], [$status, $r['error'] ?? null], 'a wrong token');
        $carla = $signed($device, 'POST', 'sync/signin', ['username' => 'carla', 'password' => 'cashier-password'])[1];
        [$status, $r] = $signed($device, 'POST', 'sync/new_password', ['action' => 'decline'], $carla['person_id'] . '.' . $carla['person_token']);
        $this->assertSame([409, 'not_due'], [$status, $r['error'] ?? null], 'nothing asked of the cashier');
        $this->assertTrue(self::asked());
        [$status, $r] = $signed($device, 'POST', 'sync/new_password', ['action' => 'decline'], $due);
        $this->assertSame([200, true, false], [$status, $r['ok'] ?? null, $r['new_password_due'] ?? null], json_encode($r));
        $this->assertFalse(self::asked());
        $this->assertSame('manager · declined the new-password reminder · S24', (string) self::pdo()->query("SELECT summary FROM rpos_activity WHERE action = 'auth.new_password_declined' ORDER BY activity_id DESC LIMIT 1")->fetchColumn());
        [$status] = $signed($device, 'GET', 'sync/passkeys', null, $due);
        $this->assertSame(200, $status, 'the token is kept');
        [$status, $r] = $signed($device, 'POST', 'sync/new_password', ['action' => 'decline'], $due);
        $this->assertSame([409, 'not_due'], [$status, $r['error'] ?? null], 'once');
        [$status, $r] = $signed($device, 'POST', 'sync/signin', ['username' => 'manager', 'password' => 'manager-password']);
        $this->assertSame([200, false, false], [$status, $r['new_password_due'], array_key_exists('new_password_message', $r)], 'never asked again');
        // an admin asks again: the rest of this test goes on from there
        $this->assertSame(['person_id' => 2, 'due' => true], self::cli(['admin-due', self::$slug]));
        [, $r] = $signed($device, 'POST', 'sync/signin', ['username' => 'manager', 'password' => 'manager-password']);
        $this->assertTrue($r['new_password_due']);
        $due = '2.' . $r['person_token'];
        $minted = $token_hash();

        // set: signin's own answer with a new token (nothing asked now); the token from before ended, the activity line
        // names the device
        [$status, $r] = $signed($device, 'POST', 'sync/new_password', ['username' => 'manager', 'password' => 'manager-password', 'new_password' => 'my-own-password']);
        $this->assertSame(200, $status, json_encode($r));
        $this->assertSame([true, 2, 'manager', 'password', false], [$r['ok'], $r['person_id'], $r['username'], $r['method'], $r['new_password_due']]);
        $this->assertArrayNotHasKey('new_password_message', $r);
        $this->assertSame(43, strlen($r['person_token']));
        $this->assertIsInt($r['password_at']);
        $this->assertFalse(self::asked());
        [$status, $e] = $signed($device, 'GET', 'sync/passkeys', null, $due);
        $this->assertSame([401, 'person'], [$status, $e['error'] ?? null], 'the token from before ended with the old password');
        [$status] = $signed($device, 'GET', 'sync/passkeys', null, '2.' . $r['person_token']);
        $this->assertSame(200, $status);
        $this->assertSame('manager · in place of the password the shop was made with · S24',
            (string) self::pdo()->query("SELECT summary FROM rpos_activity WHERE action = 'auth.new_password' ORDER BY activity_id DESC LIMIT 1")->fetchColumn());
        $this->assertSame(0, (int) self::pdo()->query("SELECT COUNT(*) FROM rpos_activity WHERE summary LIKE '%my-own-password%' OR summary LIKE '%manager-password%'")->fetchColumn());

        // once: not asked any more (409), and the new password signs in with nothing due
        [$status, $r] = $signed($device, 'POST', 'sync/new_password', ['username' => 'manager', 'password' => 'my-own-password', 'new_password' => 'another-password']);
        $this->assertSame([409, 'not_due', "Your password doesn't need to be replaced. Sign in with it."], [$status, $r['error'] ?? null, $r['message'] ?? null]);
        [$status, $r] = $signed($device, 'POST', 'sync/signin', ['username' => 'manager', 'password' => 'my-own-password']);
        $this->assertSame([200, false], [$status, $r['new_password_due'] ?? null], json_encode($r));
        [$status] = $signed($device, 'POST', 'sync/signin', ['username' => 'manager', 'password' => 'manager-password']);
        $this->assertSame(401, $status, 'the old password refused');
    }
}

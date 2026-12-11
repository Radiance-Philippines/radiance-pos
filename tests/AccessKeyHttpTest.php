<?php
use PHPUnit\Framework\TestCase;
use Radiance\AccessKey;

/*
 * Access keys over HTTP (#213; owner, 2026-11-03/04: a key from the admin signs its holder in as the key's label with
 * the owner's rights, even while the shop is closed; revocable; every use logged), through Trongate, modules/guard and
 * modules/login, on a throwaway shop under dev/tenants (made as tools/new-shop.php makes one, removed afterwards)
 * served by `php -S` with dev/router.php; the admin's file is dev/run/keys/<slug>.json, as on the host:
 * - the closed page and the sign-in page offer "Have an access key?" and keep everything they had;
 * - a good key in ban mode signs in (the shop stays closed to everyone else), with the bar naming the key and its end,
 *   as the key's own employee with every permission the shop has, out of the shop's people, no password, no phone;
 * - a revoked key ends its session at once with a plain message (a page, and an HTMX request), so does an expired one;
 * - a wrong key is refused and the tries run out; maintenance stays closed to keys; an overdue balance and normal let
 *   a key in;
 * - every sign-in, refusal and action is in the activity log under the label; the key is in no log, file or address.
 */
require_once __DIR__ . '/../tools/new-shop.php';

final class AccessKeyHttpTest extends TestCase
{
    private static ?array $server = null;
    private static string $slug = '';
    private static string $dir = '';
    private static string $run = '';
    private static int $port = 0;
    private static ?PDO $db = null;
    /** every key a test typed, for the last test's search of the logs and files */
    private static array $typed = [];

    public static function setUpBeforeClass(): void
    {
        if (!function_exists('proc_open') || !function_exists('curl_init')) {
            return;
        }
        self::$slug = 'rpos-key-test-' . bin2hex(random_bytes(3));
        self::$dir = dirname(__DIR__) . '/dev/tenants/' . self::$slug;
        self::$run = dirname(__DIR__) . '/dev/run';
        mkdir(self::$dir, 0700, true);
        @mkdir(self::$run . '/keys', 0700, true);
        @mkdir(self::$run . '/modes', 0700, true);
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::$port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        file_put_contents(self::$dir . '/.env', 'BASE_URL=http://127.0.0.1:' . self::$port . '/' . self::$slug . "/\nENV=local\nDB_DRIVER=sqlite\n");
        rpos_new_shop_build(self::$dir . '/pos.sqlite', ['company' => 'Key Test Pharmacy', 'address' => 'Lipa', 'phone' => '', 'email' => '', 'location' => '',
            'admin_username' => 'manager', 'admin_password_hash' => password_hash('manager-password', PASSWORD_BCRYPT, ['cost' => 4])], dirname(__DIR__));
        $db = new PDO('sqlite:' . self::$dir . '/pos.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $db->exec("UPDATE app_config SET value = 'en-US' WHERE key = 'language_code'");
        $db->exec("UPDATE app_config SET value = 'english' WHERE key = 'language'");
        self::$db = $db;
        // the server's own log goes in the shop's folder, which the last test searches for the key
        self::$server = [proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . self::$port, dirname(__DIR__) . '/dev/router.php'],
            [0 => ['pipe', 'r'], 1 => ['file', self::$dir . '/server.log', 'a'], 2 => ['file', self::$dir . '/server.log', 'a']],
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
        foreach ([self::$run . '/modes/' . self::$slug . '.json', self::$run . '/keys/' . self::$slug . '.json', self::$run . '/keys/' . self::$slug . '.uses.json', self::$run . '/keys/.' . self::$slug . '.uses.lock'] as $f) {
            @unlink($f);
        }
        if (self::$dir !== '' && is_dir(self::$dir)) {
            exec('rm -rf ' . escapeshellarg(self::$dir));
        }
        foreach (glob(sys_get_temp_dir() . '/rpos-key-jar-*') ?: [] as $jar) {
            @unlink($jar);
        }
    }

    protected function setUp(): void
    {
        if (self::$server === null) {
            $this->markTestSkipped('needs proc_open and curl');
        }
        // each test starts with all its tries, the shop open and no keys
        exec('rm -rf ' . escapeshellarg(AccessKey::tries_dir(self::$dir)));
        self::mode(null);
        @unlink(self::$run . '/keys/' . self::$slug . '.json');
    }

    // ------------------------------------------------------------------ helpers

    /** @return array{0: int, 1: array<string, string>, 2: string} */
    private static function request(string $jar, string $method, string $path, array $post = [], bool $htmx = false): array
    {
        $ch = curl_init('http://127.0.0.1:' . self::$port . '/' . self::$slug . '/' . $path);
        $got = [];
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_COOKIEJAR => $jar,
            CURLOPT_COOKIEFILE => $jar,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_HTTPHEADER => $htmx ? ['HX-Request: true'] : [],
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
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post));
        }
        $body = (string) curl_exec($ch);

        return [(int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), $got, $body];
    }

    private static function jar(): string
    {
        return sys_get_temp_dir() . '/rpos-key-jar-' . bin2hex(random_bytes(4));
    }

    /** The shop's mode from the admin (run/modes/<slug>.json), null: normal (no file) */
    private static function mode(?array $mode): void
    {
        $file = self::$run . '/modes/' . self::$slug . '.json';
        if ($mode === null) {
            @unlink($file);
        } else {
            file_put_contents($file, json_encode($mode + ['set_by' => 'villenabassi@gmail.com', 'set_at' => gmdate('c')]));
        }
    }

    /** A new key, as the admin makes one */
    private static function new_key(): string
    {
        $text = '';
        for ($i = 0; $i < AccessKey::GROUPS * AccessKey::GROUP; $i++) {
            $text .= AccessKey::ALPHABET[random_int(0, strlen(AccessKey::ALPHABET) - 1)];
        }
        $key = (string) AccessKey::canonical($text);
        self::$typed[] = $key;

        return $key;
    }

    /**
     * The admin's file with these keys: id => [key, label, expires (unix), revoked]
     * @param array<string, array{0: string, 1: string, 2: int, 3?: bool}> $keys
     */
    private static function keys(array $keys): void
    {
        $entries = [];
        foreach ($keys as $id => [$key, $label, $until]) {
            $entries[] = ['id' => $id, 'hash' => AccessKey::hash(self::$slug, $key), 'label' => $label, 'expires_at' => gmdate('Y-m-d\TH:i:s\Z', $until),
                'revoked' => (bool) ($keys[$id][3] ?? false), 'revoked_at' => null, 'revoked_by' => null, 'created_by' => 'villenabassi@gmail.com', 'created_at' => gmdate('Y-m-d\TH:i:s\Z')];
        }
        file_put_contents(self::$run . '/keys/' . self::$slug . '.json', json_encode(['v' => 1, 'shop' => self::$slug, 'keys' => $entries, 'by' => 'villenabassi@gmail.com', 'at' => gmdate('c')]));
    }

    /** The CSRF token of a page's form (login: the sign-in page or, closed, the closed page) */
    private static function csrf(string $jar, string $path = 'login'): string
    {
        [, , $page] = self::request($jar, 'GET', $path);
        preg_match('/name="csrf_token" value="([0-9a-f]+)"/', $page, $m);
        TestCase::assertNotEmpty($m[1] ?? '', 'a form on ' . $path);

        return $m[1];
    }

    /** Type a key under "Have an access key?": [status, headers, the page after (login)] */
    private static function type_key(string $jar, string $key): array
    {
        [$status, $headers] = self::request($jar, 'POST', 'login/key', ['access_key' => $key, 'csrf_token' => self::csrf($jar)]);

        return [$status, $headers, self::request($jar, 'GET', 'login')];
    }

    /** Signed in with a key: [jar, the session's CSRF token] */
    private static function key_sign_in(string $key): array
    {
        $jar = self::jar();
        [$status, $headers] = self::request($jar, 'POST', 'login/key', ['access_key' => $key, 'csrf_token' => self::csrf($jar)]);
        TestCase::assertSame(302, $status, 'the key signs in');
        TestCase::assertSame('http://127.0.0.1:' . self::$port . '/' . self::$slug . '/', $headers['location'] ?? '', 'then Home');
        [$status, , $page] = self::request($jar, 'GET', 'home');
        TestCase::assertSame(200, $status, 'Home, signed in');
        preg_match('/<meta name="csrf-token" content="([0-9a-f]+)"/', $page, $m);

        return [$jar, $m[1] ?? ''];
    }

    /** @return list<array<string, mixed>> the log's rows of $action, oldest first */
    private static function logged(string $action): array
    {
        $st = self::$db->prepare('SELECT person_id, what_id, summary, after_json, ip FROM rpos_activity WHERE action = ? ORDER BY activity_id');
        $st->execute([$action]);

        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /** $needle is on $page; on failure a short excerpt of the page's words, not the whole page */
    private static function see(string $needle, string $page, string $what = ''): void
    {
        TestCase::assertTrue(str_contains($page, $needle) || str_contains($page, htmlspecialchars($needle, ENT_QUOTES, 'UTF-8')), ($what !== '' ? $what . ': ' : '') . '"' . $needle . '" is not in: ' . self::excerpt($page));
    }

    private static function not_see(string $needle, string $page, string $what = ''): void
    {
        TestCase::assertFalse(str_contains($page, $needle) || str_contains($page, htmlspecialchars($needle, ENT_QUOTES, 'UTF-8')), ($what !== '' ? $what . ': ' : '') . '"' . $needle . '" is in: ' . self::excerpt($page));
    }

    private static function excerpt(string $page): string
    {
        $text = (string) preg_replace('#<(style|script|svg)\b.*?</\1>#s', '', $page);

        return mb_substr(trim((string) preg_replace('/\s+/', ' ', strip_tags($text))), 0, 900);
    }

    /** The last row of $action */
    private static function last(string $action): array
    {
        $rows = self::logged($action);

        return $rows === [] ? [] : $rows[count($rows) - 1];
    }

    private static function person_of(string $id): int
    {
        $st = self::$db->prepare('SELECT person_id FROM employees WHERE username = ?');
        $st->execute([AccessKey::username($id)]);

        return (int) $st->fetchColumn();
    }

    // =========================================================================================================

    public function test_the_closed_page_and_the_sign_in_page_offer_a_key_and_keep_what_they_had(): void
    {
        self::mode(['mode' => 'ban']);
        [$status, , $page] = self::request(self::jar(), 'GET', 'login');
        $this->assertSame(403, $status, 'closed');
        foreach (['Account closed', "This shop's account is closed.", 'Sarado na ang account ng tindahang ito.', 'Key Test Pharmacy can no longer be used.', 'mailto:support@radianceph.com', 'Contact Radiance', 'nf-sun'] as $kept) {
            self::see($kept, $page, 'kept: ' . $kept);
        }
        self::see('Have an access key?', $page);
        self::see('May access key ka ba?', $page, 'in Taglish too, as the page is');
        $this->assertMatchesRegularExpression('#<details class="nf-key" data-rpos-access-key>#', $page, 'closed until asked');
        $this->assertMatchesRegularExpression('#<form class="nf-key-form" method="post" action="[^"]*/login/key"#', $page, 'posted, never in an address');
        self::see('name="access_key"', $page);
        // maintenance: "We'll be right back" as before, and no key
        self::mode(['mode' => 'maintenance']);
        [$status, , $page] = self::request(self::jar(), 'GET', 'login');
        $this->assertSame(503, $status);
        self::see("We'll be right back.", $page);
        self::not_see('access key', strtolower($page));
        // the sign-in page: the news, the form, the help, and the key under them
        self::mode(null);
        [$status, , $page] = self::request(self::jar(), 'GET', 'login');
        $this->assertSame(200, $status);
        foreach (['radiance-news', 'name="username"', 'name="password"', 'data-rpos-signin-help', 'login/submit'] as $kept) {
            self::see($kept, $page, 'kept: ' . $kept);
        }
        $this->assertMatchesRegularExpression('#<details class="rpos-access-key" data-rpos-access-key>#', $page);
        self::see('Have an access key?', $page);
        $this->assertLessThan(strpos($page, 'data-rpos-signin-help'), strpos($page, 'data-rpos-access-key'), 'under the sign-in form, above the help');
        $this->assertGreaterThan(strpos($page, 'name="password"'), strpos($page, 'data-rpos-access-key'));
    }

    public function test_a_good_key_signs_in_while_banned_with_the_owners_rights(): void
    {
        $key = self::new_key();
        self::keys(['a1a1a1a1a1a1a1a1' => [$key, 'Maria Santos (Demo)', time() + 3 * 86400]]);
        self::mode(['mode' => 'ban']);
        // typed as a person might: small letters, spaces for the dashes
        [$jar, $csrf] = self::key_sign_in(strtolower(str_replace('-', ' ', $key)));
        // the bar on every page, with the end; the shop's pages an owner opens
        foreach (['home', 'office', 'sales', 'items', 'receivings', 'reports', 'employees', 'config/tab/general', 'activity_log', 'cashups', 'expenses', 'customers', 'suppliers'] as $path) {
            [$status, , $page] = self::request($jar, 'GET', $path);
            $this->assertSame(200, $status, $path);
            self::see('data-rpos-access-key-bar', $page, $path);
            self::see('Maria Santos (Demo)', $page, $path);
        }
        [, , $page] = self::request($jar, 'GET', 'home');
        self::see('Signed in with an access key:', $page);
        preg_match('#<div class="rpos-key-bar[^"]*"[^>]*>(.*?)</div>#s', $page, $bar);
        $text = trim((string) preg_replace('/\s+/', ' ', strip_tags($bar[1] ?? '')));
        $this->assertMatchesRegularExpression('/^Signed in with an access key: Maria Santos \(Demo\) Access ends [A-Z][a-z]{2} \d{1,2}, \d{4} \d{1,2}:\d{2} [AP]M \((2 days 23 h|3 days 0 h) left\) Sign out$/', $text);
        self::see('data-rpos-access-key-out', $page, 'Sign out on the bar');
        // not Radiance support's: no Investigation, no application status
        [, , $page] = self::request($jar, 'GET', 'config/tab/general');
        self::not_see('name="application_status"', $page);
        self::not_see('data-rpos-support', $page);
        // the shop stays closed to everyone else, the shop's own admin too
        [$status, , $page] = self::request(self::jar(), 'GET', 'home');
        $this->assertSame(403, $status);
        $other = self::jar();
        self::request($other, 'POST', 'login/submit', ['username' => 'manager', 'password' => 'manager-password', 'csrf_token' => self::csrf($other)]);
        $this->assertSame(403, self::request($other, 'GET', 'home')[0], 'no password sign-in while closed');

        // the key's own employee: its label, no password, every permission the shop has (the owner's job), on every menu
        $person = self::person_of('a1a1a1a1a1a1a1a1');
        $this->assertGreaterThan(0, $person);
        $row = self::$db->query('SELECT p.first_name, p.last_name, e.password, e.deleted FROM employees e JOIN people p ON p.person_id = e.person_id WHERE e.person_id = ' . $person)->fetch(PDO::FETCH_ASSOC);
        $this->assertSame(['first_name' => 'Maria Santos (Demo)', 'last_name' => '', 'password' => AccessKey::UNUSABLE_HASH, 'deleted' => 0], $row);
        $all = self::$db->query('SELECT permission_id FROM permissions ORDER BY permission_id')->fetchAll(PDO::FETCH_COLUMN);
        $has = self::$db->query('SELECT permission_id FROM grants WHERE person_id = ' . $person . ' ORDER BY permission_id')->fetchAll(PDO::FETCH_COLUMN);
        $this->assertSame($all, $has, 'every permission: the owner\'s');
        $manager = self::$db->query("SELECT g.permission_id FROM grants g JOIN employees e ON e.person_id = g.person_id WHERE e.username = 'manager'")->fetchAll(PDO::FETCH_COLUMN);
        $this->assertSame([], array_values(array_diff($manager, $has)), 'at least what the shop\'s own admin has');
        $this->assertSame('office', self::$db->query("SELECT menu_group FROM grants WHERE person_id = $person AND permission_id = 'config'")->fetchColumn());
        $this->assertSame('--', self::$db->query("SELECT menu_group FROM grants WHERE person_id = $person AND permission_id = 'reports_sales'")->fetchColumn());

        // out of the shop's people: the Employees list and look-up, its form refused; no password, no phone
        [, , $page] = self::request($jar, 'GET', 'employees');
        self::not_see(AccessKey::USERNAME, $page);
        [, , $json] = self::request($jar, 'GET', 'employees/suggest?term=Maria');
        $this->assertSame([], json_decode($json, true));
        [$status, , $body] = self::request($jar, 'GET', 'employees/view/' . $person, [], true);
        $this->assertNotSame(200, $status);
        [, , $page] = self::request($jar, 'GET', 'home/profile', [], true);
        self::see('It has no password.', $page);
        self::not_see('name="current_password"', $page);
        self::not_see('phone_link', $page, 'no My phone');
        [$status] = self::request($jar, 'POST', 'home/phone_link', ['csrf_token' => $csrf], true);
        $this->assertSame(403, $status);
        $this->assertSame(0, (int) self::$db->query('SELECT COUNT(*) FROM rpos_phone_links WHERE person_id = ' . $person)->fetchColumn());
        // its username is no one's at the sign-in page (answered as any wrong sign-in)
        self::mode(null);
        $wrong = self::jar();
        self::request($wrong, 'POST', 'login/submit', ['username' => AccessKey::username('a1a1a1a1a1a1a1a1'), 'password' => AccessKey::UNUSABLE_HASH, 'csrf_token' => self::csrf($wrong)]);
        [, , $page] = self::request($wrong, 'GET', 'login');
        self::see('The username or the password is wrong.', $page);
        self::mode(['mode' => 'ban']);

        // the log: signed in, under the label; its other rows carry it; the uses file for the admin's list
        $in = self::logged('access_key.signed_in');
        $this->assertCount(1, $in);
        $this->assertSame($person, (int) $in[0]['person_id']);
        $this->assertStringContainsString('Access key: Maria Santos (Demo)', $in[0]['summary']);
        $this->assertSame('a1a1a1a1a1a1a1a1', json_decode($in[0]['after_json'], true)['key']);
        $this->assertSame('ban', json_decode($in[0]['after_json'], true)['mode']);
        $uses = json_decode((string) file_get_contents(self::$run . '/keys/' . self::$slug . '.uses.json'), true);
        $this->assertSame(1, $uses['keys']['a1a1a1a1a1a1a1a1']['uses']);
        // an action: the holder signs out from the bar, logged under the label
        [$status] = self::request($jar, 'POST', 'login/logout', ['csrf_token' => $csrf]);
        $this->assertSame(302, $status);
        $out = self::last('auth.sign_out');
        $this->assertSame([$person, 'Access key: Maria Santos (Demo)'], [(int) $out['person_id'], $out['summary']]);
        $this->assertSame(403, self::request($jar, 'GET', 'home')[0], 'signed out: closed again');
        // signing in again: the same employee, a second use
        self::key_sign_in($key);
        $this->assertSame($person, self::person_of('a1a1a1a1a1a1a1a1'));
        $this->assertSame(1, (int) self::$db->query("SELECT COUNT(*) FROM employees WHERE username LIKE '~access-key:%'")->fetchColumn());
        $uses = json_decode((string) file_get_contents(self::$run . '/keys/' . self::$slug . '.uses.json'), true);
        $this->assertSame(2, $uses['keys']['a1a1a1a1a1a1a1a1']['uses']);
    }

    public function test_a_key_revoked_mid_session_signs_out_at_once(): void
    {
        $key = self::new_key();
        $until = time() + 86400;
        self::keys(['b2b2b2b2b2b2b2b2' => [$key, 'Revoked Demo', $until]]);
        self::mode(['mode' => 'ban']);
        [$jar] = self::key_sign_in($key);
        [$htmx, $htmx_csrf] = self::key_sign_in($key);
        self::keys(['b2b2b2b2b2b2b2b2' => [$key, 'Revoked Demo', $until, true]]);
        // the next page: signed out, closed, and why
        [$status, , $page] = self::request($jar, 'GET', 'sales');
        $this->assertSame(403, $status);
        self::see('Your access key was turned off by Radiance, so you were signed out.', $page);
        self::not_see('data-rpos-access-key-bar', $page);
        $this->assertSame(403, self::request($jar, 'GET', 'home')[0], 'still signed out');
        // an HTMX request (a partial, the chat's heartbeat): the page reloads into the closed page
        [$status, $headers] = self::request($htmx, 'POST', 'chat/presence', ['csrf_token' => $htmx_csrf], true);
        $this->assertSame(403, $status);
        $this->assertSame('true', $headers['hx-refresh'] ?? '', 'the page reloads into the closed page');
        [$status, , $page] = self::request($htmx, 'GET', 'home');
        $this->assertSame(403, $status);
        $ended = self::logged('access_key.ended');
        $this->assertCount(2, $ended);
        $this->assertStringStartsWith('revoked · Access key: Revoked Demo', $ended[0]['summary']);
        // the key itself no longer signs in
        $again = self::jar();
        [, , [, , $page]] = self::type_key($again, $key);
        self::see('This access key was turned off by Radiance.', $page);
        $this->assertSame(403, self::request($again, 'GET', 'home')[0]);
        $this->assertSame('revoked · Revoked Demo', self::last('access_key.failed')['summary']);
        // open (normal), the same: the sign-in page says why
        self::keys(['b2b2b2b2b2b2b2b2' => [$key, 'Revoked Demo', $until]]);
        self::mode(null);
        [$open] = self::key_sign_in($key);
        @unlink(self::$run . '/keys/' . self::$slug . '.json');
        [$status, $headers] = self::request($open, 'GET', 'items');
        $this->assertSame(302, $status);
        $this->assertStringEndsWith('/login', $headers['location'] ?? '');
        [, , $page] = self::request($open, 'GET', 'login');
        self::see('Your access key no longer works, so you were signed out.', $page);
    }

    public function test_an_expired_key_is_refused_and_ends_its_session(): void
    {
        $old = self::new_key();
        $soon = self::new_key();
        self::keys(['c3c3c3c3c3c3c3c3' => [$old, 'Expired Demo', time() - 60], 'c4c4c4c4c4c4c4c4' => [$soon, 'Soon Demo', time() + 3]]);
        self::mode(['mode' => 'ban']);
        $jar = self::jar();
        [$status, $headers, [$after, , $page]] = self::type_key($jar, $old);
        $this->assertSame(302, $status);
        $this->assertStringEndsWith('/login', $headers['location'] ?? '');
        $this->assertSame(403, $after);
        self::see('This access key has expired. Ask Radiance for a new one.', $page);
        $this->assertMatchesRegularExpression('#<details class="nf-key" data-rpos-access-key open>#', $page, 'opened with the reason');
        self::not_see($old, $page, 'the key is not written back');
        $this->assertSame('expired · Expired Demo', self::last('access_key.failed')['summary']);
        // a key that ends while its holder works: signed out at its end
        [$jar] = self::key_sign_in($soon);
        [, , $page] = self::request($jar, 'GET', 'home');
        self::see('is-soon', $page, 'the bar warns in its last hour');
        sleep(4);
        [$status, , $page] = self::request($jar, 'GET', 'home');
        $this->assertSame(403, $status);
        self::see('Your access key has expired, so you were signed out.', $page);
        $this->assertSame('expired · Access key: Soon Demo', self::last('access_key.ended')['summary']);
    }

    public function test_a_wrong_key_is_refused_and_the_tries_run_out(): void
    {
        $key = self::new_key();
        self::keys(['d4d4d4d4d4d4d4d4' => [$key, 'Tries Demo', time() + 3600]]);
        self::mode(['mode' => 'ban']);
        $failed = count(self::logged('access_key.failed'));
        $jar = self::jar();
        foreach ([self::new_key(), 'RAK-hello', self::new_key(), self::new_key(), self::new_key()] as $i => $wrong) {
            [, , [$status, , $page]] = self::type_key($jar, $wrong);
            $this->assertSame(403, $status, 'try ' . ($i + 1));
            self::see("That key didn't work.", $page, 'try ' . ($i + 1));
        }
        // the tries are used: even the good key waits
        [, , [$status, , $page]] = self::type_key($jar, $key);
        $this->assertSame(403, $status);
        self::see('Too many tries from this connection. Try again in', $page);
        self::type_key(self::jar(), $key);
        $this->assertSame(403, self::request($jar, 'GET', 'home')[0], 'not signed in');
        // logged: five refusals with their reasons, by no one, with the address; "too many tries" once
        $rows = array_slice(self::logged('access_key.failed'), $failed);
        $this->assertSame(['unknown', 'malformed', 'unknown', 'unknown', 'unknown'], array_column($rows, 'summary'));
        $this->assertSame([0], array_values(array_unique(array_map('intval', array_column($rows, 'person_id')))));
        $this->assertSame(['127.0.0.1'], array_values(array_unique(array_column($rows, 'ip'))));
        $this->assertCount(1, self::logged('access_key.limited'));
        $this->assertSame(0, self::person_of('d4d4d4d4d4d4d4d4'), 'no employee for a key that never signed in');
        // a key in the address is not read, closed or open
        exec('rm -rf ' . escapeshellarg(AccessKey::tries_dir(self::$dir)));
        $address = self::jar();
        $this->assertSame(403, self::request($address, 'GET', 'login/key?access_key=' . rawurlencode($key))[0]);
        $this->assertSame(403, self::request($address, 'GET', 'home')[0]);
        self::mode(null);
        [$status, $headers] = self::request($address, 'GET', 'login/key?access_key=' . rawurlencode($key));
        $this->assertSame(302, $status);
        $this->assertStringEndsWith('/login', $headers['location'] ?? '');
        $this->assertSame(302, self::request($address, 'GET', 'home')[0], 'not signed in');
    }

    public function test_maintenance_stays_closed_to_keys(): void
    {
        $key = self::new_key();
        self::keys(['e5e5e5e5e5e5e5e5' => [$key, 'Maintenance Demo', time() + 3600]]);
        // signed in before: maintenance shows "We'll be right back" to the holder too, and keeps the session
        [$jar] = self::key_sign_in($key);
        $other = self::jar();
        $other_csrf = self::csrf($other);
        self::mode(['mode' => 'maintenance']);
        [$status, , $page] = self::request($jar, 'GET', 'home');
        $this->assertSame(503, $status);
        self::see("We'll be right back.", $page);
        // a key typed now (by hand: the page offers none) is refused
        [$status] = self::request($other, 'POST', 'login/key', ['access_key' => $key, 'csrf_token' => $other_csrf]);
        $this->assertSame(302, $status);
        $this->assertSame(503, self::request($other, 'GET', 'home')[0]);
        $this->assertSame('maintenance', self::last('access_key.failed')['summary'], 'not even looked up while closed for maintenance');
        // back to normal: the holder goes on where they were
        self::mode(null);
        [$status, , $page] = self::request($jar, 'GET', 'home');
        $this->assertSame(200, $status);
        self::see('data-rpos-access-key-bar', $page);
        // and the refused one, back on the sign-in page, says it was maintenance
        [, , $page] = self::request($other, 'GET', 'login');
        self::see('Access keys work again once it is back.', $page);
    }

    public function test_an_overdue_balance_and_normal_let_a_key_in(): void
    {
        $key = self::new_key();
        self::keys(['f6f6f6f6f6f6f6f6' => [$key, 'Balance Demo', time() + 3600]]);
        self::mode(['mode' => 'balance', 'balance' => ['amount' => 199900, 'due' => date('Y-m-d', strtotime('-3 days')), 'mop' => 'GCash']]);
        $manager = self::jar();
        self::request($manager, 'POST', 'login/submit', ['username' => 'manager', 'password' => 'manager-password', 'csrf_token' => self::csrf($manager)]);
        $this->assertSame(302, self::request($manager, 'GET', 'home')[0], 'past the due date: no new password sign-in');
        [$jar] = self::key_sign_in($key);
        [, , $page] = self::request($jar, 'GET', 'home');
        self::see('data-rpos-access-key-bar', $page);
        self::see('Unpaid balance', $page, 'the balance bar still shows');
        self::mode(null);
        self::key_sign_in($key);
    }

    /** the last test: the keys every test above typed */
    public function test_the_key_is_in_no_log_file_or_address(): void
    {
        // everything the tests typed, its 30 symbols too, against the activity log (every column), the shop's folder (its
        // file, sessions, tries, the server's own log) and the admin's run/keys
        $this->assertNotEmpty(self::$typed);
        $rows = json_encode(self::$db->query('SELECT * FROM rpos_activity')->fetchAll(PDO::FETCH_ASSOC));
        self::$db->exec('PRAGMA wal_checkpoint(TRUNCATE)');
        $files = '';
        foreach ([self::$dir, self::$run . '/keys'] as $root) {
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $f) {
                if ($f->isFile()) {
                    $files .= file_get_contents($f->getPathname());
                }
            }
        }
        $log = (string) @file_get_contents(self::$dir . '/server.log');
        $this->assertNotSame('', $log, 'the server log was read');
        foreach (self::$typed as $key) {
            foreach ([$key, str_replace('-', '', substr($key, 4)), strtolower($key)] as $form) {
                $this->assertFalse(str_contains($rows, $form), 'the activity log has a key');
                $this->assertFalse(str_contains($files, $form), 'a file has a key');
            }
        }
    }
}

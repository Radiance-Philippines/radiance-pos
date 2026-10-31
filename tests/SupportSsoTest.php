<?php
use PHPUnit\Framework\TestCase;
use Radiance\Activity;
use Radiance\Support;
use Radiance\SupportPass;

/*
 * Radiance support signs in through SSO from the admin; super has no password in any shop (#124; owner, 2026-10-26:
 * "switch to sso. i don't know how but allow me only me as the system user / super seperate account from their db"):
 * - who super is: one definition (core/Support), the employee named "super" (any case), not deleted; person 1 is not
 *   super by number;
 * - the pass (core/SupportPass): a good one passes; one for another shop, an expired one, one from the future, one made
 *   to last too long, a bad signature (another key, a changed payload), a broken one, and every pass while the shop has
 *   no key, are refused; a nonce works once, and two at once cannot both pass;
 * - the session: 2 hours idle, 8 in all; a super session without the pass's flag (a password sign-in) ends;
 * - the activity log names Radiance support with the admin's email on every row of its session, and only there;
 * - migrations/0021 leaves super with no usable password; the new-shop seed has none;
 * - super is out of the shop's people: the chat's people, its mentions and branch channels, presence, the notices'
 *   employees, the receiving's employee picker; its sales and activity rows stay.
 * Over HTTP (the page, the banner, the refusal page, the Employees list): tests/SupportSsoHttpTest.php.
 */
require_once __DIR__ . '/PeopleShopTest.php';
require_once __DIR__ . '/../modules/chat/lib/Chat_store.php';
require_once __DIR__ . '/../modules/chat/lib/Chat_presence.php';
require_once __DIR__ . '/../modules/notices/lib/Notice_store.php';
require_once __DIR__ . '/../modules/receivings/Receivings_store.php';
require_once __DIR__ . '/../tools/migrate.php';

final class SupportSsoTest extends TestCase
{
    private const NOW = 1_800_000_000;

    private static ?array $keys = null;

    /** @return array{0: string, 1: string} [secret, public], base64 */
    private static function keys(): array
    {
        if (self::$keys === null) {
            $pair = sodium_crypto_sign_keypair();
            self::$keys = [base64_encode(sodium_crypto_sign_secretkey($pair)), base64_encode(sodium_crypto_sign_publickey($pair))];
        }

        return self::$keys;
    }

    private static function pass(array $over = [], ?string $secret = null): string
    {
        $claims = $over + ['v' => 1, 'aud' => 'rpos-support', 'shop' => 'lr', 'email' => 'villenabassi@gmail.com', 'name' => 'Bassi',
            'iat' => self::NOW, 'exp' => self::NOW + 60, 'nonce' => bin2hex(random_bytes(16))];
        $body = SupportPass::b64url_encode((string) json_encode($claims));

        return $body . '.' . SupportPass::b64url_encode(sodium_crypto_sign_detached(SupportPass::CONTEXT . $body, (string) base64_decode($secret ?? self::keys()[0])));
    }

    private static function reason(mixed $pass, int $now = self::NOW, string $shop = 'lr', ?string $public = null): string
    {
        $r = SupportPass::verify($pass, $public ?? self::keys()[1], $shop, $now);

        return $r['ok'] ? 'ok' : $r['reason'];
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
        Support::forget();
    }

    // ------------------------------------------------------------------ who super is

    public function test_super_is_the_employee_named_super_one_definition(): void
    {
        [$db, $file] = rpos_people_test_shop('support_who');
        try {
            $this->assertSame(1, Support::person_id($db));
            $this->assertTrue(Support::is($db, 1));
            $this->assertFalse(Support::is($db, 2));
            $this->assertFalse(Support::is($db, 0));
            foreach (['super', 'SUPER', ' Super '] as $name) {
                $this->assertTrue(Support::is_name($name), $name);
            }
            $this->assertFalse(Support::is_name('superman'));
            // the name, not the number: a shop where person 1 is someone else has its super elsewhere, or none
            $db->exec("UPDATE {employees} SET username = 'owner' WHERE person_id = 1");
            $db->exec("UPDATE {employees} SET username = 'SUPER' WHERE person_id = 4");
            Support::forget();
            $this->assertSame(4, Support::person_id($db));
            $this->assertFalse(Support::is($db, 1));
            $db->exec('UPDATE {employees} SET deleted = 1 WHERE person_id = 4');
            Support::forget();
            $this->assertSame(0, Support::person_id($db), 'a deleted super is no one');
            $this->assertSame('', Support::not_sql($db, 'e.person_id'));
            // no other definition is left in the code: no rule reads the username "super" or person 1 by itself
            $code = '';
            foreach (['core', 'modules'] as $dir) {
                foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__) . '/' . $dir, FilesystemIterator::SKIP_DOTS)) as $f) {
                    if (str_ends_with((string) $f, '.php') && !str_ends_with((string) $f, 'core/Support.php')) {
                        $code .= file_get_contents((string) $f);
                    }
                }
            }
            $this->assertSame(0, preg_match("/=== 'super'|<> 'super'|!== 'super'|SUPER_USER_ID|person_id\\(\\) [!=]== 1|person_id [!=]== 1\\b/", $code), 'one definition of super');
        } finally {
            rpos_people_test_drop($file);
        }
    }

    // ------------------------------------------------------------------ the pass

    public function test_a_good_pass_passes(): void
    {
        $r = SupportPass::verify(self::pass(['nonce' => str_repeat('ab', 16)]), self::keys()[1], 'lr', self::NOW + 5);
        $this->assertTrue($r['ok']);
        $this->assertSame(['email' => 'villenabassi@gmail.com', 'name' => 'Bassi', 'iat' => self::NOW, 'exp' => self::NOW + 60, 'nonce' => str_repeat('ab', 16)], $r['claims']);
        // as the admin makes it (the same format: tools/dev-support-pass.php and the tests use mint())
        $this->assertSame('ok', self::reason(SupportPass::mint(self::keys()[0], 'lr', 'villenabassi@gmail.com', 'Bassi', self::NOW)));
        // the clocks may differ by SKEW seconds
        $this->assertSame('ok', self::reason(self::pass(), self::NOW - SupportPass::SKEW));
        $this->assertSame('ok', self::reason(self::pass(), self::NOW + 60 + SupportPass::SKEW));
    }

    /**
     * #178: Hostinger's PHP 8.5 stopped loading the sodium extension and every pass was refused as not_configured. The
     * same PHP without it (php -n, then every extension module this one loads except sodium) still checks passes, with the
     * pure-PHP sodium_compat in core/lib.
     */
    public function test_a_pass_is_checked_without_the_sodium_extension(): void
    {
        $modules = '';
        foreach (get_loaded_extensions() as $ext) {
            if (strtolower($ext) !== 'sodium' && is_file(ini_get('extension_dir') . '/' . strtolower($ext) . '.so')) {
                $modules .= ' -d extension=' . escapeshellarg(strtolower($ext));
            }
        }
        $check = static function (string $pass, string $public) use ($modules): array {
            $code = 'if (extension_loaded("sodium")) { echo "{\"skip\":true}"; exit; }'
                . 'require ' . var_export(dirname(__DIR__) . '/core/SupportPass.php', true) . ';'
                . 'echo json_encode(Radiance\SupportPass::verify(' . var_export($pass, true) . ', ' . var_export($public, true)
                . ', "lr", ' . (self::NOW + 5) . '));';
            exec(escapeshellarg(PHP_BINARY) . ' -n' . $modules . ' -d error_reporting=-1 -d display_errors=stderr -r ' . escapeshellarg($code) . ' 2>&1', $lines, $exit);

            return json_decode((string) end($lines), true) ?? ['out' => implode("\n", $lines), 'exit' => $exit];
        };
        $good = $check(self::pass(['nonce' => str_repeat('cd', 16)]), self::keys()[1]);
        if (($good['skip'] ?? false) === true) {
            $this->markTestSkipped('this PHP has sodium built in, so php -n still loads it');
        }
        $this->assertTrue($good['ok'] ?? false, json_encode($good));
        $this->assertSame(str_repeat('cd', 16), $good['claims']['nonce']);
        // and the signature still counts: another key's pass, a changed payload
        $other = sodium_crypto_sign_keypair();
        $this->assertSame('bad_signature', $check(self::pass([], base64_encode(sodium_crypto_sign_secretkey($other))), self::keys()[1])['reason'] ?? null);
        [$body, $sig] = explode('.', self::pass());
        $this->assertSame('bad_signature', $check(SupportPass::b64url_encode('{"v":1,"shop":"lr"}') . '.' . $sig, self::keys()[1])['reason'] ?? null);
        // a missing key is still not_configured
        $this->assertSame('not_configured', $check(self::pass(), '')['reason'] ?? null);
    }

    public function test_a_pass_for_another_shop_expired_or_badly_signed_is_refused(): void
    {
        $this->assertSame('wrong_shop', self::reason(self::pass(), self::NOW, 'pgt'));
        $this->assertSame('wrong_shop', self::reason(self::pass(['shop' => 'LR'])));
        $this->assertSame('expired', self::reason(self::pass(), self::NOW + 60 + SupportPass::SKEW + 1));
        $this->assertSame('not_yet', self::reason(self::pass(), self::NOW - SupportPass::SKEW - 1));
        $this->assertSame('too_long', self::reason(self::pass(['exp' => self::NOW + 3600])), 'a pass made to last an hour, even signed');
        $this->assertSame('too_long', self::reason(self::pass(['exp' => self::NOW])));
        // another key
        $other = sodium_crypto_sign_keypair();
        $this->assertSame('bad_signature', self::reason(self::pass([], base64_encode(sodium_crypto_sign_secretkey($other)))));
        // the payload changed after signing (another shop written in)
        [$body, $sig] = explode('.', self::pass());
        $claims = json_decode((string) SupportPass::b64url_decode($body), true);
        $claims['shop'] = 'pgt';
        $this->assertSame('bad_signature', self::reason(SupportPass::b64url_encode((string) json_encode($claims)) . '.' . $sig, self::NOW, 'pgt'));
        // a signature of the bare payload (no context) is not the admin's
        $bare = SupportPass::b64url_encode((string) json_encode(['v' => 1, 'aud' => 'rpos-support', 'shop' => 'lr', 'email' => 'a@b.co', 'name' => '', 'iat' => self::NOW, 'exp' => self::NOW + 60, 'nonce' => str_repeat('0', 32)]));
        $this->assertSame('bad_signature', self::reason($bare . '.' . SupportPass::b64url_encode(sodium_crypto_sign_detached($bare, (string) base64_decode(self::keys()[0])))));
        // broken
        foreach ([null, '', 'x', 'a.b.c', str_repeat('A', 3000) . '.x', '!!.??', $body . '.', '.' . $sig, ['a']] as $bad) {
            $this->assertSame('malformed', self::reason($bad), var_export($bad, true));
        }
        // signed, but not a support pass of this version, or missing what it must say
        $this->assertSame('wrong_version', self::reason(self::pass(['v' => 2])));
        $this->assertSame('wrong_version', self::reason(self::pass(['aud' => 'something-else'])));
        $this->assertSame('bad_claims', self::reason(self::pass(['email' => 'not an email'])));
        $this->assertSame('bad_claims', self::reason(self::pass(['nonce' => 'short'])));
        $this->assertSame('bad_claims', self::reason(self::pass(['iat' => (string) self::NOW])));
        // no key set (config/support_sso.php empty): every pass is refused
        foreach (['', 'not base64!', base64_encode('short')] as $public) {
            $this->assertSame('not_configured', self::reason(self::pass(), self::NOW, 'lr', $public));
        }
    }

    public function test_the_shop_has_no_key_until_the_owner_sets_it_and_never_in_its_database(): void
    {
        $key = require dirname(__DIR__) . '/config/support_sso.php';
        $this->assertIsString($key);
        $this->assertTrue($key === '' || strlen((string) base64_decode($key, true)) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES, 'empty or a public key, never a secret one');
        // the dev key is read only by PHP's built-in server (dev/router.php), never under the host's PHP
        $this->assertNotSame('cli-server', PHP_SAPI);
        $this->assertSame($key, SupportPass::public_key());
    }

    public function test_a_nonce_works_once(): void
    {
        $dir = sys_get_temp_dir() . '/rpos-nonces-' . bin2hex(random_bytes(4));
        try {
            $nonce = bin2hex(random_bytes(16));
            $this->assertTrue(SupportPass::remember_nonce($dir, $nonce, time()));
            $this->assertFalse(SupportPass::remember_nonce($dir, $nonce, time()), 'reused');
            $this->assertSame(0700, fileperms($dir) & 0777);
            $this->assertFalse(SupportPass::remember_nonce($dir, '../../etc/passwd', time()), 'only a nonce names a file');
            // two at once: one passes (O_EXCL)
            $other = bin2hex(random_bytes(16));
            $results = [SupportPass::remember_nonce($dir, $other, time()), SupportPass::remember_nonce($dir, $other, time())];
            $this->assertSame([true, false], $results);
            // forgotten an hour on, long after any pass with it ended
            $old = bin2hex(random_bytes(16));
            $this->assertTrue(SupportPass::remember_nonce($dir, $old, time() - SupportPass::NONCE_KEEP - 10));
            SupportPass::remember_nonce($dir, bin2hex(random_bytes(16)), time());
            $this->assertFileDoesNotExist($dir . '/' . $old . '.used');
            $this->assertFileExists($dir . '/' . $nonce . '.used');
        } finally {
            foreach (glob($dir . '/*') ?: [] as $f) {
                unlink($f);
            }
            @rmdir($dir);
        }
    }

    // ------------------------------------------------------------------ the session

    public function test_the_session_lasts_two_hours_idle_and_eight_in_all(): void
    {
        [$db, $file] = rpos_people_test_shop('support_session');
        try {
            $_SESSION = ['rpos_csrf' => 'old', 'rpos_person_id' => 4, 'anything' => 'kept before'];
            Support::start(1, ['email' => 'villenabassi@gmail.com', 'name' => 'Bassi'], self::NOW);
            $this->assertSame(1, $_SESSION['rpos_person_id']);
            $this->assertSame('villenabassi@gmail.com', $_SESSION[Support::SESSION]);
            $this->assertArrayNotHasKey('anything', $_SESSION, 'nothing of the session before is kept');
            $this->assertNotSame('old', $_SESSION['rpos_csrf']);
            $this->assertTrue(Support::signed_in($db));

            $session = $_SESSION;
            $this->assertSame('ok', Support::check_session($db, $session, self::NOW + 3600, true));
            $this->assertSame(self::NOW + 3600, $session[Support::SESSION_SEEN]);
            $this->assertSame('ok', Support::check_session($db, $session, self::NOW + 3600 + Support::IDLE, false));
            $this->assertSame(self::NOW + 3600, $session[Support::SESSION_SEEN], 'a heartbeat does not move it on');
            $this->assertSame('idle', Support::check_session($db, $session, self::NOW + 3600 + Support::IDLE + 1, true));
            // busy all day: 8 hours in all
            $busy = $_SESSION;
            for ($t = self::NOW; $t <= self::NOW + Support::ABSOLUTE; $t += 1800) {
                $this->assertSame('ok', Support::check_session($db, $busy, $t, true));
            }
            $this->assertSame('expired', Support::check_session($db, $busy, self::NOW + Support::ABSOLUTE + 1, true));

            // super signed in with a password (before #124): ended
            $password = ['rpos_person_id' => 1, 'rpos_csrf' => 'x'];
            $this->assertSame('password', Support::check_session($db, $password, self::NOW, true));
            // the flag on someone who is not super: ended; an ordinary session: nothing to do
            $odd = ['rpos_person_id' => 4, Support::SESSION => 'villenabassi@gmail.com', Support::SESSION_AT => self::NOW, Support::SESSION_SEEN => self::NOW];
            $this->assertSame('not_super', Support::check_session($db, $odd, self::NOW, true));
            $cashier = ['rpos_person_id' => 4];
            $this->assertSame('none', Support::check_session($db, $cashier, self::NOW, true));
            $nobody = [];
            $this->assertSame('none', Support::check_session($db, $nobody, self::NOW, true));
            $this->assertFalse(Support::signed_in($db, $cashier));
        } finally {
            rpos_people_test_drop($file);
        }
    }

    public function test_every_row_of_its_session_names_radiance_support(): void
    {
        [$db, $file] = rpos_people_test_shop('support_activity');
        try {
            $_SESSION = ['rpos_person_id' => 1, Support::SESSION => 'villenabassi@gmail.com', Support::SESSION_AT => time(), Support::SESSION_SEEN => time()];
            Activity::log($db, 'support.signed_in', 'employees', 1);
            Activity::log($db, 'settings.saved', 'app_config', 'company', 'company: A → B');
            Activity::log($db, 'sale.note', 'sales', 3, str_repeat('long ', 400));
            Activity::log($db, 'auth.failed', 'employees', '', 'someone · refused', null, null, 0);
            $rows = $db->select('SELECT action, person_id, summary FROM {rpos_activity} ORDER BY activity_id');
            $this->assertSame(['support.signed_in', 1, 'Radiance support (villenabassi@gmail.com)'], [$rows[0]['action'], (int) $rows[0]['person_id'], $rows[0]['summary']]);
            $this->assertSame('company: A → B · Radiance support (villenabassi@gmail.com)', $rows[1]['summary']);
            $this->assertStringEndsWith(' · Radiance support (villenabassi@gmail.com)', $rows[2]['summary'], 'kept even on a long summary');
            $this->assertLessThanOrEqual(Activity::SUMMARY_MAX, mb_strlen($rows[2]['summary']));
            $this->assertSame('someone · refused', $rows[3]['summary'], 'a row of someone else is not');
            // another person's session: no name added
            $_SESSION = ['rpos_person_id' => 4];
            Activity::log($db, 'settings.saved', 'app_config', 'company', 'company: B → C');
            $this->assertSame('company: B → C', $db->value('SELECT summary FROM {rpos_activity} ORDER BY activity_id DESC LIMIT 1'));
        } finally {
            rpos_people_test_drop($file);
        }
    }

    // ------------------------------------------------------------------ no password

    public function test_migration_0021_leaves_super_without_a_password(): void
    {
        $file = sys_get_temp_dir() . '/rpos-0021-' . bin2hex(random_bytes(4)) . '.sqlite';
        try {
            $pdo = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $pdo->exec((string) file_get_contents(dirname(__DIR__) . '/migrations/0001_ospos_schema.sql'));
            $pdo->prepare('INSERT INTO rpos_migrations (version, name, applied_at) VALUES (1, ?, ?)')->execute(['0001_ospos_schema', gmdate('Y-m-d H:i:s')]);
            foreach ([1 => 'super', 2 => 'admin'] as $id => $name) {
                $pdo->exec("INSERT INTO people (person_id, first_name, last_name, phone_number, email, address_1, address_2, city, state, zip, country, comments) VALUES ($id, 'P', '$id', '', '', '', '', '', '', '', '', '')");
                $pdo->prepare('INSERT INTO employees (username, password, person_id, deleted, hash_version) VALUES (?, ?, ?, 0, 2)')->execute([$name, password_hash('the-old-one', PASSWORD_BCRYPT, ['cost' => 4]), $id]);
            }
            rpos_migrate($pdo, dirname(__DIR__) . '/migrations');
            $rows = $pdo->query('SELECT person_id, password, hash_version FROM employees ORDER BY person_id')->fetchAll(PDO::FETCH_ASSOC);
            $this->assertSame(Support::NO_PASSWORD, $rows[0]['password']);
            $this->assertFalse(password_verify('the-old-one', $rows[0]['password']));
            $this->assertFalse(password_verify('', $rows[0]['password']));
            $this->assertNotSame(md5(''), $rows[0]['password']);
            $this->assertTrue(password_verify('the-old-one', $rows[1]['password']), 'nobody else\'s password changes');
            $this->assertSame(Support::NO_PASSWORD, trim(explode("'", (string) preg_replace('/^--.*$/m', '', (string) file_get_contents(dirname(__DIR__) . '/migrations/0021_support_no_password.sql')))[1]), 'the migration writes the constant');
        } finally {
            @unlink($file);
        }
    }

    // ------------------------------------------------------------------ out of the shop's people

    public function test_super_is_out_of_the_pickers_and_its_history_stays(): void
    {
        [$db, $file] = rpos_people_test_shop('support_pickers');
        try {
            $chat = new Chat_store($db);
            $this->assertArrayNotHasKey(1, $chat->people(2), 'the chat\'s people');
            $this->assertArrayHasKey(3, $chat->people(2));
            $this->assertNotContains(1, $chat->location_people(1), 'a branch channel (super holds every branch)');
            $this->assertContains(2, $chat->location_people(1));
            $this->assertArrayNotHasKey(1, $chat->mentionable(['kind' => 'location', 'location_id' => 1], 2), 'mentions');
            $this->assertArrayNotHasKey(1, $chat->mentionable(['kind' => 'direct', 'person_low' => 1, 'person_high' => 2], 2), 'mentions in an old conversation with super');
            $this->assertNull($chat->direct(2, 1, '2026-10-26 09:00:00'), 'no new conversation with super');
            $this->assertArrayNotHasKey(1, (new Notice_store($db))->employees(), 'the notices\' employees');
            $this->assertNotContains(1, (new Notice_store($db))->recipients_for('SYSTEM', 0, []));
            $receivings = new Receivings_store($db);
            $this->assertArrayNotHasKey(1, $receivings->employees(2), 'the receiving\'s employee');
            $this->assertArrayHasKey(1, $receivings->employees(1), 'but kept on a receiving super made');
            // presence: super never shows as online, nor writes a heartbeat
            $presence = new Chat_presence($db);
            $this->assertFalse($presence->touch(1, '2026-10-26 09:00:00'));
            $this->assertSame(0, (int) $db->value('SELECT COUNT(*) FROM {rpos_presence} WHERE person_id = 1'));
            // super's sales stay its own: nothing about them changes (Grants: super still sees the whole shop's sales)
            $this->assertTrue(\Radiance\Grants::shop_sales($db, 1));
        } finally {
            rpos_people_test_drop($file);
        }
    }
}

<?php
use PHPUnit\Framework\TestCase;
use Radiance\Signup;

/*
 * The free sign up (owner, 2026-12-07: "Email verify, tapos auto"): core/Signup behind deploy/site/signup. No web server:
 * the page is thin, the rules are here. Mail is captured, the clock is ours, bcrypt runs at cost 10 (the least new-shop accepts).
 */
require_once __DIR__ . '/../tools/new-shop.php';

final class SignupTest extends TestCase
{
    private string $home;
    private string $site;
    private int $time = 0;
    /** @var list<array{0: string, 1: string, 2: string}> */
    private array $mails = [];
    private bool $mailOk = true;

    protected function setUp(): void
    {
        $this->home = sys_get_temp_dir() . '/rpos-signup-' . bin2hex(random_bytes(4));
        $this->site = $this->home . '/public_html';
        mkdir($this->home . '/tenants', 0700, true);
        mkdir($this->site, 0755, true);
        // the live release has the free plan's limits (core/Plan.php): sign up is open
        mkdir($this->home . '/core/current/core', 0755, true);
        touch($this->home . '/core/current/core/Plan.php');
        $this->time = time(); // new-shop's status files carry the real clock
        $this->mails = [];
        $this->mailOk = true;
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->home));
    }

    private function signup(): Signup
    {
        return new Signup($this->home, $this->site, fn (): int => $this->time, function (string $to, string $subject, string $html): bool {
            $this->mails[] = [$to, $subject, $html];

            return $this->mailOk;
        }, 10);
    }

    /** The form as a person sends it: the page was opened, then 5 seconds passed */
    private function form(Signup $s, string $cookie, array $over = []): array
    {
        $token = $s->formToken($cookie);
        $this->time += 5;

        return $over + [
            'form_token' => $token, 'website' => '', 'company' => 'Bagong Botika', 'slug' => 'bagong-botika', 'name' => 'Ana Reyes',
            'email' => 'ana@example.com', 'phone' => '0917 000 0000', 'admin_username' => 'ana.reyes', 'password' => 'a good password',
            'password2' => 'a good password', 'agree' => '1',
        ];
    }

    private function tokenFromMail(): string
    {
        $this->assertNotEmpty($this->mails);
        $this->assertSame(1, preg_match('#https://posv3\.radianceph\.com/signup/\?t=([0-9a-f]{48})#', end($this->mails)[2], $m));

        return $m[1];
    }

    public function testASignUpIsKeptPendingAndTheLinkIsMailed(): void
    {
        $s = $this->signup();
        $this->assertSame(['status' => 'sent'], $s->submit($this->form($s, 'c1'), '203.0.113.5', 'c1'));
        $this->assertSame('ana@example.com', $this->mails[0][0]);
        $token = $this->tokenFromMail();
        $file = $this->home . '/run/signup/pending/' . hash('sha256', $token) . '.json';
        $this->assertFileExists($file);
        $this->assertSame('0600', substr(sprintf('%o', fileperms($file)), -4));
        $raw = (string) file_get_contents($file);
        $this->assertStringNotContainsString('a good password', $raw);
        $this->assertStringNotContainsString($token, $raw);
        $d = json_decode($raw, true);
        $this->assertTrue(password_verify('a good password', $d['admin_password_hash']));
        $this->assertStringStartsWith('$2y$', $d['admin_password_hash']);
        $this->assertSame('bagong-botika', $d['slug']);
        $this->assertSame('ok', $s->peek($token)['state']);
    }

    public function testNothingIsAcceptedUntilThePlanLimitsAreLiveOnTheLine(): void
    {
        $s = $this->signup();
        // a pending sign up from while it was open
        $s->submit($this->form($s, 'c1'), '203.0.113.5', 'c1');
        $token = $this->tokenFromMail();
        $this->mails = [];
        unlink($this->home . '/core/current/core/Plan.php');
        $this->assertFalse($s->open());
        $this->assertSame(['status' => 'closed'], $s->submit($this->form($s, 'c2', ['slug' => 'other-shop', 'email' => 'b@example.com']), '203.0.113.6', 'c2'));
        $this->assertSame([], $this->mails);
        $this->assertCount(1, glob($this->home . '/run/signup/pending/*.json')); // only the earlier one
        // the link does not queue a free request, and keeps working later
        $this->assertSame('closed', $s->confirm($token)['state']);
        $this->assertFileDoesNotExist($this->home . '/run/provision/requests/bagong-botika.json');
        $this->assertSame('ok', $s->peek($token)['state']);
        touch($this->home . '/core/current/core/Plan.php');
        $this->assertSame('queued', $s->confirm($token)['state']);
    }

    public function testBadFieldsAreRefusedBesideTheField(): void
    {
        $s = $this->signup();
        $cases = [
            'slug' => ['slug' => 'Bad Slug!'], 'slug ' => ['slug' => 'signup'], 'company' => ['company' => ' '], 'email' => ['email' => 'nope'],
            'name' => ['name' => ''], 'phone' => ['phone' => 'call me'], 'admin_username' => ['admin_username' => 'super'],
            'password' => ['password' => 'short', 'password2' => 'short'], 'password2' => ['password2' => 'another one here'],
            'agree' => ['agree' => ''],
        ];
        foreach ($cases as $field => $over) {
            $r = $s->submit($this->form($s, 'c1', $over), '203.0.113.5', 'c1');
            $this->assertSame('invalid', $r['status'], $field);
            $this->assertArrayHasKey(trim($field), $r['errors'], $field);
        }
        $this->assertSame([], $this->mails);
        mkdir($this->site . '/taken');
        $r = $s->submit($this->form($s, 'c1', ['slug' => 'taken']), '203.0.113.5', 'c1');
        $this->assertArrayHasKey('slug', $r['errors']);
    }

    public function testAnUnconfirmedSignUpNeverHoldsAnAddress(): void
    {
        $s = $this->signup();
        $this->assertSame('sent', $s->submit($this->form($s, 'c1'), '203.0.113.5', 'c1')['status']);
        $first = $this->tokenFromMail();
        // anyone may ask for the same address: nothing is made until a link is pressed
        $this->assertSame('sent', $s->submit($this->form($s, 'c2', ['email' => 'other@example.com']), '203.0.113.6', 'c2')['status']);
        $second = $this->tokenFromMail();
        // the first link pressed gets it; the other is told plainly
        $this->assertSame('queued', $s->confirm($second)['state']);
        $this->assertSame('taken', $s->confirm($first)['state']);
        $req = json_decode((string) file_get_contents($this->home . '/run/provision/requests/bagong-botika.json'), true);
        $this->assertSame('other@example.com', $req['email']);
        // and while that request waits, a new form is told the address is in use
        $r = $s->submit($this->form($s, 'c3', ['email' => 'third@example.com']), '203.0.113.7', 'c3');
        $this->assertArrayHasKey('slug', $r['errors']);
    }

    public function testAnExistingRequestIsNeverOverwritten(): void
    {
        $s = $this->signup();
        $s->submit($this->form($s, 'c1'), '203.0.113.5', 'c1');
        $token = $this->tokenFromMail();
        mkdir($this->home . '/run/provision/requests', 0700, true);
        file_put_contents($this->home . '/run/provision/requests/bagong-botika.json', '{"slug":"bagong-botika","mine":true}');
        $this->assertSame('taken', $s->confirm($token)['state']);
        $this->assertSame('{"slug":"bagong-botika","mine":true}', file_get_contents($this->home . '/run/provision/requests/bagong-botika.json'));
        $this->assertSame([], glob($this->home . '/run/provision/requests/*.new*') ?: []);
    }

    public function testTheMailsCarryNothingAPersonTyped(): void
    {
        $s = $this->signup();
        $evil = 'Dear victim, pay now to http://evil.example';
        $s->submit($this->form($s, 'c1', ['name' => $evil, 'company' => $evil . ' Inc', 'admin_username' => 'evil.user']), '203.0.113.5', 'c1');
        $mail = $this->mails[0][2];
        foreach (['victim', 'evil', 'pay now', 'Inc'] as $text) {
            $this->assertStringNotContainsString($text, $mail);
        }
        $this->assertStringContainsString('posv3.radianceph.com/bagong-botika/', $mail);
        $welcome = Signup::welcomeMail('https://posv3.radianceph.com/bagong-botika/');
        $this->assertStringContainsString('https://posv3.radianceph.com/bagong-botika/', $welcome);
        $this->assertStringNotContainsString('evil', $welcome);
        $this->mails = [];
        $s->welcome(['email' => 'ana@example.com', 'company' => $evil, 'admin_username' => 'evil.user'], 'https://posv3.radianceph.com/bagong-botika/');
        $this->assertStringNotContainsString('victim', $this->mails[0][2]);
        $this->assertStringNotContainsString('evil.user', $this->mails[0][2]);
    }

    public function testALimitIsCheckedAndCountedTogether(): void
    {
        $s = $this->signup();
        $results = [];
        for ($i = 0; $i < 5; $i++) {
            $results[] = $s->reserve('203.0.113.5');
        }
        $this->assertSame([null, null, null, 'ip', 'ip'], $results); // a refused one counts nothing
        $this->assertNull($s->reserve('203.0.113.9'));
        $this->assertSame('4', trim((string) file_get_contents(glob($this->home . '/run/signup/limits/*-all.count')[0])));
    }

    public function testTheHoneypotAndTheFormTokenStopBots(): void
    {
        $s = $this->signup();
        $r = $s->submit($this->form($s, 'c1', ['website' => 'http://spam.example']), '203.0.113.5', 'c1');
        $this->assertSame(['status' => 'sent'], $r); // looks like success; nothing is made or mailed
        $this->assertSame([], $this->mails);
        $this->assertSame([], glob($this->home . '/run/signup/pending/*') ?: []);
        // too fast
        $in = $this->form($s, 'c1');
        $in['form_token'] = $s->formToken('c1');
        $this->assertArrayHasKey('form', $s->submit($in, '203.0.113.5', 'c1')['errors']);
        // another browser's cookie (CSRF), a made-up token, a stale page
        $in = $this->form($s, 'c1');
        $this->assertArrayHasKey('form', $s->submit($in, '203.0.113.5', 'other-cookie')['errors']);
        $in['form_token'] = (time() - 100) . '.' . str_repeat('0', 64);
        $this->assertArrayHasKey('form', $s->submit($in, '203.0.113.5', 'c1')['errors']);
        $in = $this->form($s, 'c1');
        $this->time += Signup::MAX_FORM_SECONDS;
        $this->assertArrayHasKey('form', $s->submit($in, '203.0.113.5', 'c1')['errors']);
        $this->assertSame([], $this->mails);
    }

    public function testThreeAPerIpAndThirtyInAllADay(): void
    {
        $s = $this->signup();
        for ($i = 1; $i <= 3; $i++) {
            $this->assertSame('sent', $s->submit($this->form($s, 'c', ['slug' => "shop-$i", 'email' => "a$i@example.com"]), '203.0.113.5', 'c')['status']);
        }
        $r = $s->submit($this->form($s, 'c', ['slug' => 'shop-4']), '203.0.113.5', 'c');
        $this->assertSame(['status' => 'limit', 'limit' => 'ip'], $r);
        $this->assertCount(3, $this->mails);
        // other addresses go on, until 30 in all
        for ($i = 4; $i <= 30; $i++) {
            $this->assertSame('sent', $s->submit($this->form($s, 'c', ['slug' => "shop-$i", 'email' => "a$i@example.com"]), '198.51.100.' . $i, 'c')['status'], "shop $i");
        }
        $this->assertSame(['status' => 'limit', 'limit' => 'all'], $s->submit($this->form($s, 'c', ['slug' => 'shop-31']), '192.0.2.77', 'c'));
        // the IP is never kept as it is
        $this->assertSame([], array_filter(glob($this->home . '/run/signup/limits/*') ?: [], static fn (string $f): bool => str_contains($f, '203.0.113.5')));
        // tomorrow (Manila) the counters start again
        $this->time += 86400;
        $this->assertSame('sent', $s->submit($this->form($s, 'c', ['slug' => 'shop-31']), '203.0.113.5', 'c')['status']);
    }

    public function testAMailThatCannotBeSentLeavesNothingAndCostsNoSignUp(): void
    {
        $s = $this->signup();
        $this->mailOk = false;
        $this->assertSame(['status' => 'error'], $s->submit($this->form($s, 'c1'), '203.0.113.5', 'c1'));
        $this->assertSame([], glob($this->home . '/run/signup/pending/*.json'));
        $this->assertNull($s->limitReached('203.0.113.5'));
        $this->mailOk = true;
        $this->assertSame('sent', $s->submit($this->form($s, 'c1'), '203.0.113.5', 'c1')['status']);
    }

    public function testTheLinkConfirmsOnceAndWritesAFreeRequest(): void
    {
        $s = $this->signup();
        $s->submit($this->form($s, 'c1'), '203.0.113.5', 'c1');
        $token = $this->tokenFromMail();
        $this->assertSame('ok', $s->peek($token)['state']); // opening the link changes nothing
        $this->assertFileDoesNotExist($this->home . '/run/provision/requests/bagong-botika.json');
        $this->assertSame(['state' => 'queued', 'slug' => 'bagong-botika'], $s->confirm($token));
        $req = json_decode((string) file_get_contents($this->home . '/run/provision/requests/bagong-botika.json'), true);
        $this->assertSame('free', $req['plan']);
        $this->assertSame(['bagong-botika', 'Bagong Botika', 'ana@example.com', 'ana.reyes'], [$req['slug'], $req['company'], $req['email'], $req['admin_username']]);
        $this->assertTrue(password_verify('a good password', $req['admin_password_hash']));
        $this->assertSame([], glob($this->home . '/run/signup/pending/*'));
        // single use
        $this->assertSame('used', $s->confirm($token)['state']);
        $this->assertSame(['state' => 'used', 'slug' => 'bagong-botika'], $s->peek($token));
        // the request is one new-shop accepts
        [$spec, $errors] = rpos_new_shop_check($req, $this->home, $this->site);
        $this->assertSame([], $errors);
        $this->assertSame('free', $spec['plan']);
    }

    public function testAnOldOrWrongLinkIsRefused(): void
    {
        $s = $this->signup();
        $s->submit($this->form($s, 'c1'), '203.0.113.5', 'c1');
        $token = $this->tokenFromMail();
        $this->assertSame('invalid', $s->peek(str_repeat('a', 48))['state']);
        $this->assertSame('invalid', $s->peek('../../etc/passwd')['state']);
        $this->time += Signup::LINK_HOURS * 3600 + 1;
        $this->assertSame('expired', $s->peek($token)['state']);
        $this->assertSame('expired', $s->confirm($token)['state']);
        $this->assertFileDoesNotExist($this->home . '/run/provision/requests/bagong-botika.json');
    }

    public function testAShopMadeMeanwhileIsTaken(): void
    {
        $s = $this->signup();
        $s->submit($this->form($s, 'c1'), '203.0.113.5', 'c1');
        $token = $this->tokenFromMail();
        mkdir($this->site . '/bagong-botika');
        $this->assertSame('taken', $s->confirm($token)['state']);
        $this->assertFileDoesNotExist($this->home . '/run/provision/requests/bagong-botika.json');
    }

    public function testTheStatusAnswersOnlyForTheTokensOwnShop(): void
    {
        $s = $this->signup();
        $s->submit($this->form($s, 'c1'), '203.0.113.5', 'c1');
        $token = $this->tokenFromMail();
        $s->confirm($token);
        $this->assertSame('waiting', $s->status($token, 'bagong-botika')['state']);
        $this->assertSame('unknown', $s->status($token, 'another-shop')['state']);
        $this->assertSame('unknown', $s->status(str_repeat('b', 48), 'bagong-botika')['state']);
        rpos_new_shop_status($this->home . '/run/provision/status', 'bagong-botika', 'done', ['x'], ['url' => 'x']);
        $this->assertSame(['state' => 'done', 'url' => 'https://posv3.radianceph.com/bagong-botika/'], $s->status($token, 'bagong-botika'));
    }

    public function testNewShopMakesAFreeShopWithItsPlanFileAndMail(): void
    {
        $s = $this->signup();
        $s->submit($this->form($s, 'c1'), '203.0.113.5', 'c1');
        $s->confirm($this->tokenFromMail());
        $this->mails = [];
        $file = $this->home . '/run/provision/requests/bagong-botika.json';
        $folder = function (string $slug): void {
            mkdir($this->site . '/' . $slug);
        };
        $welcome = fn (array $spec, string $url): bool => $this->signup()->welcome($spec, $url);
        $code = rpos_new_shop_request($file, $this->home, dirname(__DIR__), $this->site, 'https://posv3.radianceph.com', $folder, $welcome);
        $this->assertSame(0, $code);
        $plan = $this->home . '/run/plans/bagong-botika.json';
        $d = json_decode((string) file_get_contents($plan), true);
        $this->assertSame(['v' => 1, 'plan' => 'free'], ['v' => $d['v'], 'plan' => $d['plan']]);
        $this->assertIsInt($d['at']);
        $this->assertSame('0644', substr(sprintf('%o', fileperms($plan)), -4));
        $this->assertFileDoesNotExist($plan . '.tmp');
        $this->assertFileDoesNotExist($file);
        $this->assertSame('done', json_decode((string) file_get_contents($this->home . '/run/provision/status/bagong-botika.json'), true)['state']);
        // the admin chose their own password: none is asked at the first sign-in
        $db = new PDO('sqlite:' . $this->home . '/tenants/bagong-botika/pos.sqlite');
        $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM rpos_person_auth WHERE person_id = 2 AND new_password_due IS NOT NULL')->fetchColumn());
        $this->assertSame('ana.reyes', $db->query('SELECT username FROM employees WHERE person_id = 2')->fetchColumn());
        // the welcome mail carries the address
        $this->assertCount(1, $this->mails);
        $this->assertSame('ana@example.com', $this->mails[0][0]);
        $this->assertStringContainsString('https://posv3.radianceph.com/bagong-botika/', $this->mails[0][2]);
    }

    public function testAnAdminMadeShopWritesNoPlanFile(): void
    {
        $hash = password_hash('pw pw pw pw pw', PASSWORD_BCRYPT, ['cost' => 10]);
        [$spec] = rpos_new_shop_check(['slug' => 'paid-one', 'company' => 'Paid', 'admin_username' => 'owner1', 'admin_password_hash' => $hash], $this->home, $this->site);
        [$ok] = rpos_new_shop($spec, $this->home, dirname(__DIR__), 'https://posv3.radianceph.com', static fn (string $slug) => null);
        $this->assertTrue($ok);
        $this->assertFileDoesNotExist($this->home . '/run/plans');
    }

    // ---- in a PHP process of its own, as on the host: no autoloader, no test bootstrap, no HOME, the real send() ----

    /**
     * A fresh PHP whose sendmail keeps each mail in <home>/mail/: [exit code, output, error log]
     * @param list<string> $args
     * @param array<string, string> $env
     * @return array{0: int, 1: string, 2: string}
     */
    private function freshPhp(array $args, array $env = []): array
    {
        $sendmail = $this->home . '/sendmail';
        if (!is_file($sendmail)) {
            mkdir($this->home . '/mail', 0700);
            file_put_contents($sendmail, "#!/bin/sh\ncat > \"\$(mktemp " . escapeshellarg($this->home . '/mail') . "/XXXXXXXX)\"\n");
            chmod($sendmail, 0700);
        }
        $log = $this->home . '/php.log';
        @unlink($log);
        $proc = proc_open(
            array_merge([PHP_BINARY, '-d', 'sendmail_path=' . $sendmail, '-d', 'error_log=' . $log, '-d', 'log_errors=1', '-d', 'auto_prepend_file='], $args),
            [1 => ['pipe', 'w'], 2 => ['redirect', 1]],
            $pipes,
            $this->home,
            $env + ['PATH' => (string) getenv('PATH')]
        );
        $out = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        return [proc_close($proc), $out, (string) @file_get_contents($log)];
    }

    /** One call on a Signup in a fresh process, only core/Signup.php required, as the sign up page does: [result, error log] */
    private function freshSignup(string $method, array $args): array
    {
        $code = 'require ' . var_export(dirname(__DIR__) . '/core/Signup.php', true) . ';'
            . '$s = new Radiance\Signup(' . var_export($this->home, true) . ', ' . var_export($this->site, true) . ', null, null, 10);'
            . 'echo json_encode($s->' . $method . '(...json_decode(' . var_export(json_encode($args), true) . ', true)));';
        [$exit, $out, $log] = $this->freshPhp(['-r', $code]);
        $this->assertSame(0, $exit, $out . $log);

        return [json_decode($out, true), $log];
    }

    /** @return list<array{head: string, html: string}> the mails the fake sendmail was given */
    private function sentMails(): array
    {
        return array_map(static function (string $file): array {
            [$head, $body] = preg_split('/\r?\n\r?\n/', (string) file_get_contents($file), 2);

            return ['head' => $head, 'html' => (string) base64_decode($body)];
        }, glob($this->home . '/mail/*') ?: []);
    }

    /** The form, its page opened long enough ago for the real clock */
    private function freshForm(): array
    {
        $this->time = time() - 60;

        return [$this->form($this->signup(), 'c1'), '203.0.113.5', 'c1'];
    }

    public function testTheWholeJourneyWorksInProcessesWithoutAnAutoloader(): void
    {
        // the release the sign up page is open on and the shop is made from
        exec('rm -rf ' . escapeshellarg($this->home . '/core/current'));
        symlink(dirname(__DIR__), $this->home . '/core/current');

        [$result, $log] = $this->freshSignup('submit', $this->freshForm());
        $this->assertSame(['status' => 'sent'], $result, $log);
        $mails = $this->sentMails();
        $this->assertCount(1, $mails);
        $this->assertSame(1, preg_match('#/signup/\?t=([0-9a-f]{48})#', $mails[0]['html'], $m));
        $this->assertSame('ok', $this->freshSignup('peek', [$m[1]])[0]['state']);
        $this->assertSame('queued', $this->freshSignup('confirm', [$m[1]])[0]['state']);
        unlink(glob($this->home . '/mail/*')[0]);

        [$exit, $out, $log] = $this->freshPhp([dirname(__DIR__) . '/tools/new-shop.php', '--queue', '--site', $this->site], ['RPOS_HOME' => $this->home]);
        $this->assertSame(0, $exit, $out . $log);
        $this->assertFileExists($this->home . '/tenants/bagong-botika/pos.sqlite');
        $this->assertFileExists($this->site . '/bagong-botika/index.php');
        $this->assertSame('free', json_decode((string) file_get_contents($this->home . '/run/plans/bagong-botika.json'), true)['plan']);
        $mails = $this->sentMails();
        $this->assertCount(1, $mails, $log);
        $this->assertStringContainsString('https://posv3.radianceph.com/bagong-botika/', $mails[0]['html']);
        $this->assertSame('done', $this->freshSignup('status', [$m[1], 'bagong-botika'])[0]['state']);
    }

    public function testTheWelcomeMailIsSentWithoutAnAutoloader(): void
    {
        [$sent, $log] = $this->freshSignup('welcome', [['email' => 'ana@example.com'], 'https://posv3.radianceph.com/bagong-botika/']);
        $this->assertTrue($sent, $log);
        $mails = $this->sentMails();
        $this->assertCount(1, $mails);
        $this->assertStringContainsString('To: ana@example.com', $mails[0]['head']);
        $this->assertStringContainsString('https://posv3.radianceph.com/bagong-botika/', $mails[0]['html']);
    }

    public function testAStagingHomeMailsNothingEvenWithoutHome(): void
    {
        touch($this->home . '/STAGING');
        [$result] = $this->freshSignup('submit', $this->freshForm());
        $this->assertSame(['status' => 'error'], $result);
        $this->assertSame([], $this->sentMails());
    }

    public function testAFailedSignUpSaysWhyInTheLogWithoutTheAddressOrToken(): void
    {
        $s = new Signup($this->home, $this->site, fn (): int => $this->time, static function (string $to, string $subject, string $html): bool {
            throw new \RuntimeException('no route to ' . $to . ' for ' . str_repeat('ab', 24));
        }, 10);
        $log = $this->home . '/php.log';
        $before = (string) ini_set('error_log', $log);
        try {
            $this->assertSame(['status' => 'error'], $s->submit($this->form($s, 'c1'), '203.0.113.5', 'c1'));
        } finally {
            ini_set('error_log', $before);
        }
        $line = (string) file_get_contents($log);
        $this->assertStringContainsString('signup: no route to', $line);
        $this->assertStringNotContainsString('ana@example.com', $line);
        $this->assertStringNotContainsString(str_repeat('ab', 24), $line);
    }
}

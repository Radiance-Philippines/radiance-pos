<?php
use PHPUnit\Framework\TestCase;
use Radiance\AcademyPass;

/*
 * Radiance Academy's pass (core/AcademyPass; radianceph docs/ACADEMY.md §API): signed exactly as the Academy checks it
 * (its test vector), the places it takes, the key file it trusts, the links' place in the code.
 */
final class AcademyPassTest extends TestCase
{
    /** The contract's vector: seed 2a x 32, this payload, this pass (the admin's tests/Feature/Academy/PassTest.php) */
    public function test_the_contracts_vector(): void
    {
        $pair = sodium_crypto_sign_seed_keypair(str_repeat("\x2a", 32));
        $this->assertSame('GX9rI+FshTLGq8g4+s1ep4m+DHaykgM0A5v6iz02jWE=', base64_encode(sodium_crypto_sign_publickey($pair)));
        $payload = ['v' => 1, 'aud' => 'rpos-academy', 'shop' => 'mercury', 'shop_name' => 'Mercury Pharmacy', 'person' => 7, 'name' => 'Ana Cruz', 'lang' => 'tl',
            'grants' => ['sales', 'cashups'], 'flags' => ['branches' => 2, 'invoices' => true, 'time_clock' => false], 'branches' => null, 'support' => null, 'demo' => false,
            'to' => 'help/sales', 'iat' => 1794787200, 'exp' => 1794787260, 'nonce' => '00112233445566778899aabbccddeeff'];
        $this->assertSame('eyJ2IjoxLCJhdWQiOiJycG9zLWFjYWRlbXkiLCJzaG9wIjoibWVyY3VyeSIsInNob3BfbmFtZSI6Ik1lcmN1cnkgUGhhcm1hY3kiLCJwZXJzb24iOjcsIm5hbWUiOiJBbmEgQ3J1eiIsImxhbmciOiJ0bCIsImdyYW50cyI6WyJzYWxlcyIsImNhc2h1cHMiXSwiZmxhZ3MiOnsiYnJhbmNoZXMiOjIsImludm9pY2VzIjp0cnVlLCJ0aW1lX2Nsb2NrIjpmYWxzZX0sImJyYW5jaGVzIjpudWxsLCJzdXBwb3J0IjpudWxsLCJkZW1vIjpmYWxzZSwidG8iOiJoZWxwL3NhbGVzIiwiaWF0IjoxNzk0Nzg3MjAwLCJleHAiOjE3OTQ3ODcyNjAsIm5vbmNlIjoiMDAxMTIyMzM0NDU1NjY3Nzg4OTlhYWJiY2NkZGVlZmYifQ.jdZXKJ1dTcWfrO8p5bWk2MVZlbH-JBM8QNHVCPQj07Rz2xuYq_mJoBYWFjfN89jgMzwLOkIFXnRUYIsoh_vVBg',
            AcademyPass::sign($payload, sodium_crypto_sign_secretkey($pair)));
    }

    public function test_the_places_and_this_sites_own_pages_for_them(): void
    {
        foreach (['home', 'help', 'help/sales', 'help/q/void-a-sale', 'tutorials', 'tutorials/benta', 'tutorials/benta?step=3', 'certified', 'certified/manager', 'me', 'training'] as $to) {
            $this->assertSame($to, AcademyPass::place($to), $to);
        }
        foreach (['', 'admin', 'help/../x', 'https://evil.example/', 'tutorials/benta?step=x', 'help/SALES', '//x', 'certified/1'] as $to) {
            $this->assertSame('home', AcademyPass::place($to), 'refused: ' . $to);
        }
        $this->assertSame('help', AcademyPass::local('help/sales'));
        $this->assertSame('tutorials/show/benta', AcademyPass::local('tutorials/benta?step=2'));
        $this->assertSame('tutorials', AcademyPass::local('tutorials'));
        $this->assertSame('certification', AcademyPass::local('certified/cashier'));
        $this->assertSame('home/profile', AcademyPass::local('me'));
        $this->assertSame('', AcademyPass::local('training'), 'Home');
    }

    public function test_the_key_file_it_trusts(): void
    {
        $secret = sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair());
        $this->assertSame($secret, AcademyPass::parse_secret(base64_encode($secret) . "\n", 0100600));
        $this->assertNull(AcademyPass::parse_secret(base64_encode($secret), 0100644), 'readable by others: not trusted');
        $this->assertNull(AcademyPass::parse_secret(base64_encode($secret), 0100640));
        $this->assertNull(AcademyPass::parse_secret(base64_encode(substr($secret, 0, 32)), 0100600), 'a seed or a public key is not the secret');
        $this->assertNull(AcademyPass::parse_secret('not base64 !!', 0100600));
        // tools/academy-keys.php: the secret written 0600, the public half printed, never over a file that is there
        $dir = sys_get_temp_dir() . '/rpos-academy-keys-' . bin2hex(random_bytes(4));
        $file = $dir . '/keys/academy-pass';
        $out = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/../tools/academy-keys.php') . ' ' . escapeshellarg($file) . ' 2>&1');
        $public = base64_decode(trim($out), true);
        $this->assertSame(32, strlen((string) $public), $out);
        $this->assertSame(0600, fileperms($file) & 0777);
        $read = AcademyPass::parse_secret((string) file_get_contents($file), (int) fileperms($file));
        $this->assertNotNull($read);
        $this->assertSame($public, sodium_crypto_sign_publickey_from_secretkey($read), 'the printed half is the file\'s public half');
        $again = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/../tools/academy-keys.php') . ' ' . escapeshellarg($file) . ' 2>&1');
        $this->assertStringContainsString('already there', $again);
        $this->assertSame($read, AcademyPass::parse_secret((string) file_get_contents($file), (int) fileperms($file)), 'untouched');
        unlink($file);
        rmdir($dir . '/keys');
        rmdir($dir);
    }

    /** The four links (Help, Sinag's strip, the footer, Get certified) go to the Academy only while it is on */
    public function test_the_links_follow_the_academys_switch(): void
    {
        $root = dirname(__DIR__);
        foreach (['modules/templates/views/radiance.php', 'modules/templates/views/footer.php', 'modules/tutorials/views/offer.php', 'modules/home/views/profile.php'] as $view) {
            $this->assertStringContainsString('\Radiance\AcademyPass::on()', (string) file_get_contents($root . '/' . $view), $view);
        }
        $this->assertStringContainsString('target="_blank" rel="noopener"', (string) file_get_contents($root . '/core/AcademyPass.php'));
        // the demo shop: never (the owner's ruling 6)
        $this->assertStringContainsString('return !Demo::on() && self::secret() !== null;', (string) file_get_contents($root . '/core/AcademyPass.php'));
        $academy = (string) file_get_contents($root . '/modules/academy/Academy.php');
        $this->assertStringContainsString("if (\\Radiance\\Demo::on()) {\n            \$this->templates->error_404();", $academy);
        $this->assertStringContainsString('if (\Radiance\Support::viewing($_SESSION) > 0) {', $academy);
        $this->assertSame(['rpos_academy_title', 'rpos_academy_viewing_as', 'rpos_academy_back', 'rpos_academy_new_tab'], array_keys((static function () use ($root): array {
            $lang = [];
            include $root . '/language/tl-PH/rpos_academy_lang.php';

            return $lang;
        })()));
    }
}

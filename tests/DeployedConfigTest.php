<?php
use PHPUnit\Framework\TestCase;
use Radiance\AppConfig;
use Radiance\DeployedConfig;

require_once __DIR__ . '/../modules/sales/Sales_mail.php';

/*
 * The settings Radiance Flow deploys onto the host (core/DeployedConfig, #393), layered over the shop's app_config:
 * - no file: nothing changes; the defaults file alone; the shop's file wins key by key;
 * - a file with another version, bad JSON or not an object is ignored whole; an unknown key or a bad value is ignored;
 *   each says so in ONE log line per file and version (not again on the next request);
 * - the SMTP password is read only by Sales_mail; never in AppConfig, the locks, the log or any JSON;
 * - Sales_mail sends with the deployed protocol, host, port, security, user, password, sender and sender's name;
 * - the new Settings lines are in both languages, same keys, same order.
 */
final class DeployedConfigTest extends TestCase
{
    private const PASS = 'FAKE-s3cret-pass-do-not-print';
    private string $home;
    /** @var list<string> */
    private array $log = [];

    protected function setUp(): void
    {
        $this->home = sys_get_temp_dir() . '/rpos-dcfg-' . bin2hex(random_bytes(4));
        mkdir($this->home . '/run/config/shops', 0700, true);
        $this->log = [];
        DeployedConfig::use($this->home, 'pgt', function (string $line): void {
            $this->log[] = $line;
        });
        AppConfig::set_all(['protocol' => 'mail', 'smtp_host' => 'own.example.com', 'smtp_port' => '25', 'smtp_crypto' => 'ssl', 'smtp_user' => 'own', 'smtp_pass' => '', 'email' => 'shop@pgt.test', 'company' => 'PGT Pharmacy']);
    }

    protected function tearDown(): void
    {
        DeployedConfig::reset();
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->home, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($this->home);
    }

    private function defaults(array|string $data): void
    {
        file_put_contents($this->home . '/run/config/posv3.json', is_string($data) ? $data : json_encode($data));
        DeployedConfig::forget(true);
    }

    private function shop(array|string $data): void
    {
        file_put_contents($this->home . '/run/config/shops/pgt.json', is_string($data) ? $data : json_encode($data));
        DeployedConfig::forget(true);
    }

    private const GMAIL = ['version' => 1, 'smtp_host' => 'smtp.gmail.com', 'smtp_port' => 465, 'smtp_crypto' => 'ssl', 'smtp_user' => 'hello@radianceph.com', 'smtp_pass' => self::PASS, 'smtp_from' => 'hello@radianceph.com', 'smtp_from_name' => 'Radiance'];

    public function test_no_file_changes_nothing(): void
    {
        $this->assertSame([], array_filter(DeployedConfig::files(), 'is_file'));
        $this->assertSame([], DeployedConfig::app_config());
        $this->assertSame([], DeployedConfig::locks());
        $this->assertSame('own.example.com', AppConfig::get('smtp_host'));
        $this->assertSame('mail', AppConfig::get('protocol'));
        $this->assertSame([], $this->log);
        DeployedConfig::use(null, null);
        $this->assertSame([], DeployedConfig::files(), 'no home, no file');
    }

    public function test_the_defaults_file_alone_is_layered_over_app_config(): void
    {
        $this->defaults(self::GMAIL);
        $this->assertSame('smtp.gmail.com', AppConfig::get('smtp_host'));
        $this->assertSame('465', AppConfig::get('smtp_port'));
        $this->assertSame('ssl', AppConfig::get('smtp_crypto'));
        $this->assertSame('hello@radianceph.com', AppConfig::get('smtp_user'));
        $this->assertSame('smtp', AppConfig::get('protocol'), 'a file with a host: the protocol is SMTP');
        $this->assertSame('shop@pgt.test', AppConfig::get('email'), "the shop's own business email is not the sender's");
        $this->assertSame('', AppConfig::get('smtp_pass'), 'the password never goes through AppConfig');
        $this->assertSame(['smtp_host' => true, 'smtp_port' => true, 'smtp_crypto' => true, 'smtp_user' => true, 'protocol' => true, 'smtp_pass' => true], DeployedConfig::locks());
        $this->assertSame([], $this->log);
    }

    public function test_the_shops_file_wins_key_by_key(): void
    {
        $this->defaults(self::GMAIL);
        $this->shop(['version' => 1, 'smtp_host' => 'smtp.shop.test', 'smtp_crypto' => 'none']);
        $this->assertSame('smtp.shop.test', AppConfig::get('smtp_host'));
        $this->assertSame('', AppConfig::get('smtp_crypto'), 'none is app_config\'s empty security');
        $this->assertSame('465', AppConfig::get('smtp_port'), 'the key the shop file lacks keeps the defaults');
        $this->assertSame('hello@radianceph.com', AppConfig::get('smtp_user'));
        $this->assertSame(self::PASS, DeployedConfig::secret('smtp_pass'));
    }

    public function test_a_shop_file_alone_and_a_bad_slug(): void
    {
        $this->shop(['version' => 1, 'smtp_host' => 'only.shop.test']);
        $this->assertSame('only.shop.test', AppConfig::get('smtp_host'));
        DeployedConfig::use($this->home, '../pgt');
        $this->assertSame('own.example.com', AppConfig::get('smtp_host'), 'a slug that is not one reads no shop file');
        $this->assertCount(1, DeployedConfig::files());
    }

    public function test_a_file_with_another_version_or_that_is_not_an_object_is_ignored_whole(): void
    {
        foreach ([['version' => 2, 'smtp_host' => 'x.test'], ['smtp_host' => 'x.test'], '{not json', '[1,2]', '"text"', '{"version":"1","smtp_host":"x.test"}'] as $bad) {
            $this->log = [];
            $this->defaults($bad);
            $this->assertSame('own.example.com', AppConfig::get('smtp_host'), is_string($bad) ? $bad : json_encode($bad));
            $this->assertSame([], DeployedConfig::locks());
            $this->assertCount(1, $this->log, 'one line');
            $this->assertStringContainsString('posv3.json ignored', $this->log[0]);
        }
    }

    public function test_an_unknown_key_or_a_bad_value_is_ignored_with_one_line_per_file_and_version(): void
    {
        $this->defaults(['version' => 1, 'smtp_host' => 'smtp.gmail.com', 'smtp_port' => '465', 'smtp_crypto' => 'starttls', 'smtp_from' => 'not-an-email', 'colour' => 'red', 'smtp_user' => "a\nb", 'smtp_pass' => '']);
        $this->assertSame('smtp.gmail.com', AppConfig::get('smtp_host'));
        $this->assertSame('25', AppConfig::get('smtp_port'), 'a port as text is not an int');
        $this->assertSame('ssl', AppConfig::get('smtp_crypto'));
        $this->assertSame('own', AppConfig::get('smtp_user'), 'a value with a line break, or none, is not taken');
        $this->assertNull(DeployedConfig::get('smtp_from'));
        $this->assertNull(DeployedConfig::secret('smtp_pass'));
        AppConfig::get('smtp_port');
        $this->assertCount(1, $this->log, 'once, not on each read');
        $this->assertStringContainsString('unknown key "colour"', $this->log[0]);
        foreach (['smtp_port', 'smtp_crypto', 'smtp_from', 'smtp_user', 'smtp_pass'] as $key) {
            $this->assertStringContainsString('invalid value for ' . $key, $this->log[0]);
        }
        // the next request (the same file read again): the marker under run/cache keeps it from being said again
        DeployedConfig::forget(true);
        AppConfig::get('smtp_port');
        $this->assertCount(1, $this->log, 'the next request: not again');
        // a new version of the file says it again
        file_put_contents($this->home . '/run/config/posv3.json', json_encode(['version' => 1, 'smtp_host' => 'smtp.gmail.com', 'extra' => 1]));
        DeployedConfig::forget(true);
        AppConfig::get('smtp_port');
        $this->assertCount(2, $this->log);
    }

    public function test_a_changed_file_is_read_again_by_its_stat(): void
    {
        $this->defaults(['version' => 1, 'smtp_host' => 'a.test']);
        $this->assertSame('a.test', AppConfig::get('smtp_host'));
        file_put_contents($this->home . '/run/config/posv3.json', json_encode(['version' => 1, 'smtp_host' => 'bb.test']));
        DeployedConfig::forget(); // the next request: the files are statted, not all read again
        $this->assertSame('bb.test', AppConfig::get('smtp_host'));
        unlink($this->home . '/run/config/posv3.json');
        DeployedConfig::forget();
        $this->assertSame('own.example.com', AppConfig::get('smtp_host'), "the shop's own value is back when the file is gone");
    }

    public function test_the_password_never_appears_anywhere_but_the_sender(): void
    {
        $this->defaults(self::GMAIL + ['colour' => self::PASS]); // even a mistake in the file's keys
        $this->shop(['version' => 1, 'smtp_pass' => self::PASS . '2']);
        $everything = json_encode([DeployedConfig::app_config(), DeployedConfig::locks(), DeployedConfig::get('smtp_pass'), DeployedConfig::files(), $this->log]);
        $this->assertStringNotContainsString(self::PASS, $everything);
        $this->assertStringNotContainsString('s3cret', implode("\n", $this->log));
        $mail = Sales_mail::from_settings();
        $settings = (new ReflectionProperty($mail, 'settings'))->getValue($mail);
        $this->assertSame(self::PASS . '2', $settings['smtp_pass'], 'Sales_mail sends with it, in clear, the shop file first');
        $this->assertStringNotContainsString(self::PASS, $mail->message('a@b.test', 'Hi', '<p>Hi</p>')['headers']);
    }

    public function test_sales_mail_sends_with_what_was_deployed(): void
    {
        $this->defaults(self::GMAIL);
        $mail = Sales_mail::from_settings();
        $settings = (new ReflectionProperty($mail, 'settings'))->getValue($mail);
        $this->assertSame(['smtp', 'smtp.gmail.com', '465', 'ssl', 'hello@radianceph.com', self::PASS, 'hello@radianceph.com', 'Radiance'],
            [$settings['protocol'], $settings['smtp_host'], $settings['smtp_port'], $settings['smtp_crypto'], $settings['smtp_user'], $settings['smtp_pass'], $settings['email'], $settings['company']]);
        $this->assertTrue($mail->configured());
        $this->assertStringContainsString('From: Radiance <hello@radianceph.com>', $mail->message('c@d.test', 'Receipt', '<p>x</p>')['headers']);
        // no file: the shop's own, as before
        unlink($this->home . '/run/config/posv3.json');
        DeployedConfig::forget(true);
        $own = (new ReflectionProperty(Sales_mail::from_settings(), 'settings'))->getValue(Sales_mail::from_settings());
        $this->assertSame(['mail', 'own.example.com', 'shop@pgt.test', 'PGT Pharmacy', ''], [$own['protocol'], $own['smtp_host'], $own['email'], $own['company'], $own['smtp_pass']]);
    }

    public function test_the_settings_lines_are_in_both_languages_in_the_same_order(): void
    {
        $keys = static function (string $lang): array {
            preg_match_all('/^\$lang\["(rpos_config_(?:set_by_radiance(?:_note)?|email_sent_from))"\] = "(.+)";$/m', (string) file_get_contents(__DIR__ . '/../language/' . $lang . '/rpos_config_lang.php'), $m);

            return array_combine($m[1], $m[2]);
        };
        $en = $keys('en-US');
        $fil = $keys('tl-PH');
        $this->assertSame(['rpos_config_set_by_radiance', 'rpos_config_set_by_radiance_note', 'rpos_config_email_sent_from'], array_keys($en));
        $this->assertSame(array_keys($en), array_keys($fil));
        $this->assertSame('Set by Radiance', $en['rpos_config_set_by_radiance']);
        $this->assertSame('Itinakda ng Radiance', $fil['rpos_config_set_by_radiance']);
    }
}

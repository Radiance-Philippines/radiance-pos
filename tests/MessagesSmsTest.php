<?php
use PHPUnit\Framework\TestCase;

/*
 * modules/messages/lib/Sms_lib.php (RadOSPOS libraries/Sms_lib.php): "sent" only with the whole gateway account
 * (user name, the password that decrypts with the shop's key, the sender) and a phone and a message; nothing is ever
 * sent (RadOSPOS has no gateway call); RPOS_SMS_CAPTURE writes what would have gone out, never the password.
 */
require_once __DIR__ . '/../modules/messages/lib/Sms_lib.php';

final class MessagesSmsTest extends TestCase
{
    private const KEY = 'test-encryption-key-0123456789abcdef';
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/rpos-sms-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        @rmdir($this->dir);
    }

    private function settings(array $change = []): array
    {
        return $change + ['msg_uid' => 'radiance', 'msg_pwd' => \RposConfig\Crypt::encrypt('gateway-secret', self::KEY), 'msg_src' => 'PGT Pharmacy'];
    }

    public function testNeedsTheWholeAccountAPhoneAndAMessage(): void
    {
        $sms = new Sms_lib($this->settings(), self::KEY, $this->dir);
        $this->assertTrue($sms->send('09171234567', 'Your order is ready'));
        foreach ([['msg_uid' => ''], ['msg_pwd' => ''], ['msg_src' => '']] as $missing) {
            $this->assertFalse((new Sms_lib($this->settings($missing), self::KEY, $this->dir))->send('09171234567', 'x'), json_encode($missing));
        }
        $this->assertFalse($sms->send('', 'x'));
        $this->assertFalse($sms->send('09171234567', ''));
        // PHP empty(), as RadOSPOS: "0" counts as empty
        $this->assertFalse($sms->send('0', 'x'));
        $this->assertFalse($sms->send('09171234567', '0'));
        // a password that is not this shop's (another key, a copied plain value) cannot be read: not sent
        $this->assertFalse((new Sms_lib($this->settings(), 'another-key-for-another-shop', $this->dir))->send('09171234567', 'x'));
        $this->assertFalse((new Sms_lib($this->settings(['msg_pwd' => 'gateway-secret']), self::KEY, $this->dir))->send('09171234567', 'x'));
        $this->assertFalse((new Sms_lib($this->settings(), '', $this->dir))->send('09171234567', 'x'));
    }

    public function testTheCaptureHoldsWhatWouldHaveGoneOutButNeverThePassword(): void
    {
        $sms = new Sms_lib($this->settings(), self::KEY, $this->dir);
        $this->assertTrue($sms->send('09171234567,09181234567', "Salamat po! 50% off & ñ\nbukas"));
        $files = glob($this->dir . '/sms-*.json');
        $this->assertCount(1, $files);
        $raw = (string) file_get_contents($files[0]);
        $record = json_decode($raw, true);
        $this->assertSame('09171234567,09181234567', $record['phone']);
        $this->assertSame("Salamat po! 50% off & ñ\nbukas", $record['message']);
        $this->assertSame(rawurlencode("Salamat po! 50% off & ñ\nbukas"), $record['message_urlencoded']);
        $this->assertSame(['PGT Pharmacy', 'radiance'], [$record['originator'], $record['username']]);
        $this->assertStringNotContainsString('gateway-secret', $raw);
        $this->assertSame('0700', substr(sprintf('%o', fileperms($this->dir)), -4));
        // a refused message is not captured
        $sms->send('', 'x');
        $this->assertCount(1, glob($this->dir . '/sms-*.json'));
    }

    public function testWithoutACaptureNothingIsWrittenAndNothingIsSent(): void
    {
        $sms = new Sms_lib($this->settings(), self::KEY, null);
        $this->assertTrue($sms->send('09171234567', 'x'));
        $this->assertDirectoryDoesNotExist($this->dir);
    }
}

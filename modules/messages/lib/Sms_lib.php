<?php
require_once dirname(__DIR__, 2) . '/config/lib/Crypt.php';

/**
 * Sending an SMS (RadOSPOS libraries/Sms_lib.php, upstream OSPOS's as it is): the gateway account is the shop's
 * Settings > Mensahe (app_config msg_uid, msg_pwd, msg_src; msg_pwd stored encrypted the CodeIgniter way, read with
 * modules/config's Crypt and the shop's ENCRYPTION_KEY). As there:
 * - nothing is sent and the answer is "unsuccessfully sent" when the user name, the password (or a password that
 *   does not decrypt with this shop's key), the sender, the phone or the message is empty (PHP empty(): "0" too);
 * - otherwise the message is URL-encoded and the answer is "successfully sent". RadOSPOS's Sms_lib has NO gateway
 *   call: its two examples (a generic http://x.x.x.x/send_sms?username=..&password=..&src=..&dst=..&msg=..&dr=1 and
 *   textmarketer.co.uk's /gateway/ API) are commented out, so a live OSPOS shop sends nothing and says it did.
 *   radiance-pos does the same: a live send calls no gateway, opens no connection, sends nothing.
 * The capture transport (tests and local runs): with RPOS_SMS_CAPTURE=<folder> in the shop's .env (or the
 * environment), every message that would have gone out is written there as one JSON file (time, the phone as typed,
 * the message, the sender, the account's user name; never the password). Unit-tested: tests/MessagesSmsTest.php.
 */
final class Sms_lib
{
    /**
     * @param array{msg_uid?: string, msg_pwd?: string, msg_src?: string} $settings the shop's app_config values
     * @param string $key the shop's ENCRYPTION_KEY ('' = none: the password cannot be read)
     * @param string|null $capture_dir RPOS_SMS_CAPTURE, or null
     */
    public function __construct(private array $settings, private string $key, private ?string $capture_dir = null)
    {
    }

    /** The shop's own settings, key and capture folder */
    public static function for_shop(): self
    {
        $capture = (string) ($GLOBALS['rpos_env']['RPOS_SMS_CAPTURE'] ?? (getenv('RPOS_SMS_CAPTURE') ?: ''));

        return new self(
            [
                'msg_uid' => \Radiance\AppConfig::get('msg_uid'),
                'msg_pwd' => \Radiance\AppConfig::get('msg_pwd'),
                'msg_src' => \Radiance\AppConfig::get('msg_src'),
            ],
            \RposConfig\Crypt::key(),
            $capture !== '' ? $capture : null
        );
    }

    /** sendSMS($phone, $message): true when it "went out" (see above), false when something it needs is empty */
    public function send(string $phone, string $message): bool
    {
        $username = (string) ($this->settings['msg_uid'] ?? '');
        $stored = (string) ($this->settings['msg_pwd'] ?? '');
        $password = $stored !== '' ? (string) \RposConfig\Crypt::decrypt($stored, $this->key) : '';
        $originator = (string) ($this->settings['msg_src'] ?? '');

        if (empty($username) || empty($password) || empty($phone) || empty($message) || empty($originator)) {
            return false;
        }

        // RadOSPOS: "make sure passed string is url encoded", then the gateway call it does not have
        $encoded = rawurlencode($message);
        if ($this->capture_dir !== null) {
            return $this->capture($phone, $message, $encoded, $originator, $username);
        }

        return true;
    }

    /** The capture transport: one JSON file per message in the capture folder (made 0700 when missing) */
    private function capture(string $phone, string $message, string $encoded, string $originator, string $username): bool
    {
        $dir = rtrim($this->capture_dir, '/');
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            error_log('radiance-pos sms capture: cannot create ' . $dir);

            return false;
        }
        $file = $dir . '/sms-' . date('Ymd-His') . '-' . bin2hex(random_bytes(4)) . '.json';
        $record = [
            'at' => date('Y-m-d H:i:s'),
            'phone' => $phone,
            'message' => $message,
            'message_urlencoded' => $encoded,
            'originator' => $originator,
            'username' => $username,
            'gateway' => 'none: RadOSPOS Sms_lib has no gateway call; captured, not sent',
        ];

        return @file_put_contents($file, json_encode($record, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n", LOCK_EX) !== false;
    }
}

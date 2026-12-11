<?php
require_once __DIR__ . '/../config/lib/Crypt.php';

/**
 * Sending a receipt or an invoice by email (with the shop's
 * Settings > System > Email values): HTML mail from the shop's email address and name, by the shop's protocol:
 *   mail      PHP mail()
 *   sendmail  the shop's mailpath (-oi -t)
 *   smtp      the shop's SMTP host / port / user / password (decrypted with modules/config/lib/Crypt.php), ssl or
 *             tls (STARTTLS), smtp_timeout
 * Offered only when the shop has email set up (configured()): a sender address, and the protocol has what it needs.
 * A capture transport (a callable) takes the place of sending: the tests use it, never real mail; a local shop's
 * .env RPOS_MAIL_CAPTURE=<folder> writes each message there as a .eml file instead of sending it.
 * No PDF attached: the invoice is in the mail itself (HTML).
 */
final class Sales_mail
{
    /** The stock invoice email message the shops started with (it speaks of a PDF attachment radiance-pos does not make) */
    public const DEFAULT_INVOICE_MESSAGE = 'Dear {CU}, In attachment the receipt for sale {ISEQ}';

    /** @var callable|null fn(array $message): bool */
    private $transport;

    /** @param array<string, string> $settings app_config values (email, company, protocol, mailpath, smtp_*) with smtp_pass in clear */
    public function __construct(private array $settings, ?callable $transport = null)
    {
        $this->transport = $transport;
    }

    /** The shop's own settings; the capture folder of a local shop's .env replaces sending */
    public static function from_settings(): self
    {
        $settings = [];
        foreach (['email', 'company', 'protocol', 'mailpath', 'smtp_host', 'smtp_user', 'smtp_port', 'smtp_timeout', 'smtp_crypto'] as $key) {
            $settings[$key] = \Radiance\AppConfig::get($key);
        }
        $stored = \Radiance\AppConfig::get('smtp_pass');
        $settings['smtp_pass'] = $stored === '' ? '' : (string) (\RposConfig\Crypt::decrypt($stored, \RposConfig\Crypt::key()) ?? '');
        // what Radiance Flow deployed (core/DeployedConfig, #393): host, port, crypto, user and protocol came in through
        // AppConfig; the password (in clear, never stored) and the sender are taken here, for sending only
        $settings['smtp_pass'] = \Radiance\DeployedConfig::secret('smtp_pass') ?? $settings['smtp_pass'];
        $settings['email'] = (string) (\Radiance\DeployedConfig::get('smtp_from') ?? $settings['email']);
        $settings['company'] = (string) (\Radiance\DeployedConfig::get('smtp_from_name') ?? $settings['company']);
        $capture = (string) ($GLOBALS['rpos_env']['RPOS_MAIL_CAPTURE'] ?? '');
        $transport = null;
        if ($capture !== '') {
            $transport = static function (array $message) use ($capture): bool {
                if (!is_dir($capture) && !@mkdir($capture, 0700, true)) {
                    return false;
                }

                return file_put_contents($capture . '/' . date('Ymd-His') . '-' . bin2hex(random_bytes(3)) . '.eml', $message['headers'] . "\r\n\r\n" . $message['body']) !== false;
            };
        }

        return new self($settings, $transport);
    }

    /** The shop can send mail: a sender address, and what the protocol needs */
    public function configured(): bool
    {
        if (!filter_var($this->settings['email'] ?? '', FILTER_VALIDATE_EMAIL)) {
            return false;
        }
        if ($this->transport !== null) {
            return true;
        }

        return match ($this->settings['protocol'] ?? 'mail') {
            'smtp' => trim($this->settings['smtp_host'] ?? '') !== '' && (int) ($this->settings['smtp_port'] ?? 0) > 0,
            'sendmail' => self::runnable((string) ($this->settings['mailpath'] ?? '')),
            default => function_exists('mail') && self::runnable((string) ini_get('sendmail_path')),
        };
    }

    /** A command line's program can be run ("/usr/sbin/sendmail -t -i") */
    private static function runnable(string $command): bool
    {
        $program = strtok(trim($command), ' ');

        return $program !== false && $program !== '' && is_file($program) && is_executable($program);
    }

    /**
     * The mail as it is sent: headers (From the shop, To, Subject, HTML in UTF-8) and the body. Line breaks in the
     * address, name and subject are dropped, so nothing can add a header.
     * @return array{to: string, subject: string, headers: string, body: string}
     */
    public function message(string $to, string $subject, string $html): array
    {
        $clean = static fn (string $s): string => trim(str_replace(["\r", "\n"], ' ', $s));
        $encode = static fn (string $s): string => preg_match('/[^\x20-\x7e]/', $s) ? '=?UTF-8?B?' . base64_encode($s) . '?=' : $s;
        $from = $clean((string) $this->settings['email']);
        $name = str_replace('"', '', $clean((string) ($this->settings['company'] ?? '')));
        $to = $clean($to);
        $subject = $clean($subject);
        $headers = implode("\r\n", [
            'Date: ' . date('r'),
            'From: ' . ($name !== '' ? $encode($name) . ' ' : '') . '<' . $from . '>',
            'To: <' . $to . '>',
            'Subject: ' . $encode($subject),
            'Message-ID: <' . bin2hex(random_bytes(8)) . '@' . (explode('@', $from)[1] ?? 'localhost') . '>',
            'MIME-Version: 1.0',
            'Content-Type: text/html; charset=UTF-8',
            'Content-Transfer-Encoding: base64',
            'User-Agent: RadiancePOS',
        ]);

        return ['to' => $to, 'subject' => $subject, 'headers' => $headers, 'body' => rtrim(chunk_split(base64_encode($html), 76, "\r\n"))];
    }

    /** Email_lib::sendEmail(): true when the mail was handed over */
    public function send(string $to, string $subject, string $html): bool
    {
        if (!filter_var($to, FILTER_VALIDATE_EMAIL) || !$this->configured()) {
            return false;
        }
        $message = $this->message($to, $subject, $html);
        // staging: only a capture folder takes mail (config/config.php forces one); never smtp, sendmail or mail()
        if ($this->transport === null && \Radiance\Staging::refuse('mail to ' . $to)) {
            return false;
        }
        try {
            if ($this->transport !== null) {
                return (bool) ($this->transport)($message);
            }

            return match ($this->settings['protocol'] ?? 'mail') {
                'smtp' => $this->smtp($message),
                'sendmail' => $this->sendmail($message),
                default => $this->php_mail($message),
            };
        } catch (\Throwable $e) {
            error_log('radiance-pos mail: ' . $e->getMessage());

            return false;
        }
    }

    private function php_mail(array $message): bool
    {
        // mail() takes To and Subject apart, and the other headers
        $headers = preg_replace('/^(To|Subject): .*\r\n/m', '', $message['headers'] . "\r\n");

        return mail($message['to'], $this->header_value($message['headers'], 'Subject'), $message['body'], rtrim((string) $headers));
    }

    private function sendmail(array $message): bool
    {
        // only the program runnable() checked, quoted, with its fixed options: nothing else in the setting reaches a shell
        $program = (string) strtok(trim((string) $this->settings['mailpath']), ' ');
        $pipe = @popen(escapeshellarg($program) . ' -oi -t', 'w');
        if ($pipe === false) {
            return false;
        }
        fwrite($pipe, $message['headers'] . "\r\n\r\n" . $message['body'] . "\r\n");

        return pclose($pipe) === 0;
    }

    private function smtp(array $message): bool
    {
        $host = trim((string) $this->settings['smtp_host']);
        $port = (int) $this->settings['smtp_port'];
        $timeout = max(1, (int) ($this->settings['smtp_timeout'] ?? 5));
        $crypto = (string) ($this->settings['smtp_crypto'] ?? '');
        // TLS 1.2 or 1.3 only, the server's certificate checked (SSL on connect and STARTTLS alike)
        $tls = stream_context_create(['ssl' => ['crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT, 'verify_peer' => true, 'verify_peer_name' => true]]);
        $socket = @stream_socket_client(($crypto === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port, $errno, $error, $timeout, STREAM_CLIENT_CONNECT, $tls);
        if ($socket === false) {
            error_log('radiance-pos mail: ' . $error);

            return false;
        }
        stream_set_timeout($socket, $timeout);
        $say = static function (?string $line, int $expect) use ($socket): bool {
            if ($line !== null) {
                fwrite($socket, $line . "\r\n");
            }
            $reply = '';
            while (($row = fgets($socket, 515)) !== false) {
                $reply .= $row;
                if (strlen($row) < 4 || $row[3] !== '-') {
                    break;
                }
            }

            return (int) substr($reply, 0, 3) === $expect;
        };
        $me = gethostname() ?: 'localhost';
        $ok = $say(null, 220) && $say('EHLO ' . $me, 250);
        if ($ok && $crypto === 'tls') {
            $ok = $say('STARTTLS', 220) && stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT) && $say('EHLO ' . $me, 250);
        }
        if ($ok && ($this->settings['smtp_user'] ?? '') !== '') {
            $ok = $say('AUTH LOGIN', 334) && $say(base64_encode((string) $this->settings['smtp_user']), 334) && $say(base64_encode((string) $this->settings['smtp_pass']), 235);
        }
        $ok = $ok && $say('MAIL FROM:<' . $this->settings['email'] . '>', 250) && $say('RCPT TO:<' . $message['to'] . '>', 250) && $say('DATA', 354);
        if ($ok) {
            // a line starting with a dot is doubled (RFC 5321 4.5.2)
            $data = preg_replace('/^\./m', '..', $message['headers'] . "\r\n\r\n" . $message['body']);
            $ok = $say($data . "\r\n.", 250);
        }
        $say('QUIT', 221);
        fclose($socket);

        return $ok;
    }

    private function header_value(string $headers, string $name): string
    {
        return preg_match('/^' . preg_quote($name, '/') . ': (.*)$/m', $headers, $m) ? trim($m[1]) : '';
    }

    /**
     * The invoice mail's text (Settings > invoice_email_message) with its tokens: {ISEQ} the invoice
     * number, {CO} "POS n", {CU} the customer's name; other tokens are left out
     */
    public static function invoice_text(string $text, ?string $invoice_number, int $sale_id, string $customer): string
    {
        return (string) preg_replace_callback('/\{([^\s\{\}:]+)(?::([^\s\{\}:]+))?\}/', static function (array $m) use ($invoice_number, $sale_id, $customer): string {
            $value = match ($m[1]) {
                'ISEQ' => (string) $invoice_number,
                'CO' => 'POS ' . $sale_id,
                'CU' => $customer,
                default => '',
            };

            return !empty($m[2]) ? str_pad($value, (int) $m[2], '0', STR_PAD_LEFT) : $value;
        }, $text);
    }

    /**
     * The email's brand colour (#79: "make the theme relative to the brand"): the shop logo's (core/Brand), else
     * Radiance's blue. The customer email and the order to a supplier (modules/orders) share it.
     */
    public static function brand(string $logo): string
    {
        if ($logo !== '' && defined('RPOS_TENANT_DIR')) {
            return \Radiance\Brand::color(\Radiance\Uploads::dir() . '/' . $logo, RPOS_TENANT_DIR . '/cache');
        }

        return \Radiance\Brand::DEFAULT;
    }

    /**
     * The logo as the email shows it: a link to the shop's own uploads (mail programs do not show pictures written
     * into the mail), or on a local shop (http) the picture in the mail, so the preview shows it; '' with no logo
     */
    public static function logo_src(string $logo): string
    {
        if ($logo !== '' && preg_match('#^https://#', rpos_url()) === 1) {
            return rpos_url('uploads/' . rawurlencode($logo));
        }
        $file = \Radiance\Uploads::dir() . '/' . $logo;
        if ($logo !== '' && is_file($file) && preg_match('/\.(png|jpe?g|gif|webp)$/i', $logo, $m)) {
            return 'data:image/' . strtolower(str_replace('jpg', 'jpeg', $m[1])) . ';base64,' . base64_encode((string) file_get_contents($file));
        }

        return '';
    }

    /** The shop's footer line for the email: without the rows of = - * _ typed to divide a paper receipt (#79) */
    public static function footer_text(string $text): string
    {
        $lines = array_filter(array_map('trim', preg_split('/\R/u', $text) ?: []), static fn (string $l): bool => $l !== '' && preg_match('/^[=\-*_~.\s]+$/u', $l) !== 1);

        return trim(implode("\n", $lines));
    }

    /** Whether the shop still has the stock invoice message (it speaks of an attachment radiance-pos does not send) */
    public static function is_default_message(string $message): bool
    {
        return trim($message) === '' || trim($message) === self::DEFAULT_INVOICE_MESSAGE;
    }
}

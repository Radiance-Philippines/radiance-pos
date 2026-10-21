<?php
namespace RposConfig;

/**
 * The secrets on the System tab (smtp_pass, msg_pwd, mailchimp_api_key, mailchimp_list_id) are stored the way OSPOS's
 * CodeIgniter 3 Encryption library writes them, so a shop's copied values still read and OSPOS can read ours:
 * AES-128-CBC with a random IV, keys derived from the shop's ENCRYPTION_KEY by HKDF-SHA512 ("encryption", and
 * "authentication" for the HMAC), stored as hex(HMAC-SHA512(base64)) . base64(IV . ciphertext).
 */
final class Crypt
{
    private const CIPHER = 'aes-128-cbc';

    /** The shop's key (.env ENCRYPTION_KEY); '' when it is missing or still OSPOS's placeholder */
    public static function key(): string
    {
        $key = (string) ($GLOBALS['rpos_env']['ENCRYPTION_KEY'] ?? '');

        return $key === 'YOUR KEY' ? '' : $key;
    }

    public static function encrypt(string $plain, string $key): string
    {
        if ($key === '') {
            throw new \InvalidArgumentException('radiance-pos: no encryption key');
        }
        $iv = random_bytes(openssl_cipher_iv_length(self::CIPHER));
        $raw = openssl_encrypt($plain, self::CIPHER, self::encryption_key($key), OPENSSL_RAW_DATA, $iv);
        if ($raw === false) {
            throw new \RuntimeException('radiance-pos: encryption failed');
        }
        $data = base64_encode($iv . $raw);

        return hash_hmac('sha512', $data, self::hmac_key($key)) . $data;
    }

    /** The plain text, or null when the value was not written with this key (or is not encrypted at all) */
    public static function decrypt(string $stored, string $key): ?string
    {
        if ($key === '' || strlen($stored) <= 128) {
            return null;
        }
        $hmac = substr($stored, 0, 128);
        $data = substr($stored, 128);
        if (!hash_equals(hash_hmac('sha512', $data, self::hmac_key($key)), $hmac)) {
            return null;
        }
        $raw = base64_decode($data, true);
        $iv_size = openssl_cipher_iv_length(self::CIPHER);
        if ($raw === false || strlen($raw) <= $iv_size) {
            return null;
        }
        $plain = openssl_decrypt(substr($raw, $iv_size), self::CIPHER, self::encryption_key($key), OPENSSL_RAW_DATA, substr($raw, 0, $iv_size));

        return $plain === false ? null : $plain;
    }

    /** CI_Encryption::hkdf($key, 'sha512', NULL, strlen($key), 'encryption'); openssl takes the first 16 bytes */
    private static function encryption_key(string $key): string
    {
        return hash_hkdf('sha512', $key, strlen($key), 'encryption');
    }

    private static function hmac_key(string $key): string
    {
        return hash_hkdf('sha512', $key, 0, 'authentication');
    }
}

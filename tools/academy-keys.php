<?php
/**
 * Radiance Academy's pass key (core/AcademyPass; radianceph docs/ACADEMY.md §API 1), made once on the POS v3 host:
 *   php tools/academy-keys.php <secret file>     e.g. ~/radiance-pos/run/keys/academy-pass
 * Makes an Ed25519 pair (libsodium), writes the SECRET half (64 bytes, base64) to the file with mode 0600 (never over
 * a file that is there: changing keys adds the new public half beside the old first), and prints only the PUBLIC half
 * (32 bytes, base64), for radianceph admin/config/academy.php pass.public_keys. The secret is never printed or logged.
 */
if (PHP_SAPI !== 'cli') {
    exit(1);
}
$file = $argv[1] ?? '';
if ($file === '' || !function_exists('sodium_crypto_sign_keypair')) {
    fwrite(STDERR, "usage: php tools/academy-keys.php <secret file> (needs libsodium)\n");
    exit(2);
}
if (file_exists($file)) {
    fwrite(STDERR, "academy-keys: $file is already there; nothing written\n");
    exit(3);
}
$dir = dirname($file);
if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
    fwrite(STDERR, "academy-keys: $dir could not be made\n");
    exit(4);
}
$pair = sodium_crypto_sign_keypair();
$old = umask(0077);
$tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
$ok = file_put_contents($tmp, base64_encode(sodium_crypto_sign_secretkey($pair)) . "\n") !== false && chmod($tmp, 0600) && rename($tmp, $file);
umask($old);
if (!$ok) {
    @unlink($tmp);
    fwrite(STDERR, "academy-keys: $file could not be written\n");
    exit(5);
}
echo base64_encode(sodium_crypto_sign_publickey($pair)), "\n";
sodium_memzero($pair);

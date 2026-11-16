<?php
/**
 * POS v3's host key for Radiance ID (radiance-pos #321; core/RadianceId; radianceph docs/IAM.md §4.12, §API 1), made
 * once on the POS v3 host, after the owner's dialog:
 *   php tools/iam-keys.php                      writes ~/radiance-pos/run/keys/iam-host (RPOS_HOME: another home)
 * Makes an Ed25519 pair (libsodium; sodium_compat when the PHP has no extension, as core/SupportPass loads it), writes
 * the SECRET half (64 bytes, base64) to the file with mode 0600 in a 0700 folder, never over a file that is there
 * (changing keys adds the new public half beside the old in the admin first), and prints only the PUBLIC half (32
 * bytes, base64) and its key id (the first 16 hex of the SHA-256 of the public half), for radianceph
 * admin/config/iam.php pos_keys. The secret is never printed or logged. core/RadianceId reads the file only when it is
 * closed to everyone but its owner (core/AcademyPass::parse_secret).
 *   php tools/iam-keys.php --seal               (P3a, #366) the POS host's SEAL key instead: an X25519 pair
 *                                               (sodium_crypto_box_keypair, the 64 bytes, base64) in run/keys/iam-seal, once per POS
 *                                               host, 0600 in the 0700 folder, never over a file that is there. Radiance ID seals
 *                                               every cache entry's secrets to its public half (radianceph admin/config/iam.php
 *                                               pos_seal_keys); prints the public half and its key id (the first 16 hex of the
 *                                               SHA-256 of the public half). The secret half is never printed.
 */
if (PHP_SAPI !== 'cli') {
    exit(1);
}
require_once dirname(__DIR__) . '/core/autoload.php';

$seal = ($argv[1] ?? '') === '--seal';
if (count($argv) > 2 || (count($argv) === 2 && !$seal)) {
    fwrite(STDERR, "usage: php tools/iam-keys.php [--seal]   (writes <RPOS_HOME or ~/radiance-pos>/run/keys/iam-host, or iam-seal)\n");
    exit(2);
}
\Radiance\SupportPass::sodium();
$file = \Radiance\RadianceId::key_path();
if ($seal && $file !== null) {
    $file = dirname($file) . '/' . \Radiance\RadianceIdCache::SEAL_FILE;
}
if ($file === null || !function_exists('sodium_crypto_sign_keypair')) {
    fwrite(STDERR, "iam-keys: no radiance-pos home (HOME or RPOS_HOME), or no libsodium\n");
    exit(2);
}
if (file_exists($file)) {
    fwrite(STDERR, "iam-keys: $file is already there; nothing written\n");
    exit(3);
}
$dir = dirname($file);
if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
    fwrite(STDERR, "iam-keys: $dir could not be made\n");
    exit(4);
}
$pair = $seal ? sodium_crypto_box_keypair() : sodium_crypto_sign_keypair();
$old = umask(0077);
// fopen 'x' makes the file only when no file has the name (never over another key), 0600 under this umask; no temp
// file, so a failure leaves nothing behind. (Hostinger disables link(): the first version left its temp files there.)
$fh = @fopen($file, 'x');
$ok = $fh !== false && fwrite($fh, base64_encode($seal ? $pair : sodium_crypto_sign_secretkey($pair)) . "\n") !== false && fflush($fh);
if ($fh !== false) {
    fclose($fh);
    if (!$ok) {
        @unlink($file); // our own half-written file, never someone else's (fopen 'x' made it)
    }
}
$ok = $ok && chmod($file, 0600);
umask($old);
if (!$ok) {
    fwrite(STDERR, "iam-keys: $file could not be written\n");
    exit(5);
}
$public = $seal ? sodium_crypto_box_publickey($pair) : sodium_crypto_sign_publickey($pair);
echo 'public key: ', base64_encode($public), "\n";
echo 'key id: ', \Radiance\RadianceId::key_id($public), "\n";
fwrite(STDERR, "iam-keys: the secret half is in $file (0600); put the public key in radianceph admin/config/iam.php " . ($seal ? 'pos_seal_keys' : 'pos_keys') . "\n");
$pair = '';

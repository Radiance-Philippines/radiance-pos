#!/usr/bin/env php
<?php
declare(strict_types=1);

/*
 * tools/dev-support-pass.php: sign in as Radiance support on a LOCAL shop (dev/serve.sh, dev/router.php), the way
 * admin.radianceph.com does on the host (#124). Super has no password any more; this is the local way in.
 *
 *   php tools/dev-support-pass.php <slug> [--base http://127.0.0.1:8096] [--email you@example.com] [--name "Your Name"]
 *
 * The first run makes a dev key pair in dev/tenants/<slug>/ (support-sso-dev.key 0600 and .pub; never in git). Only
 * PHP's built-in server trusts its public half (dev/router.php defines it, core/SupportPass::public_key reads it only
 * under the cli-server SAPI), so it opens nothing on the host, whose shops trust config/support_sso.php alone.
 * Prints the address to open: it works once, within 60 seconds.
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require_once dirname(__DIR__) . '/core/SupportPass.php';

/** The dev key pair of a local shop's folder, made the first time: [secret (base64), public (base64)] */
function rpos_dev_support_keys(string $tenant): array
{
    $secret_file = $tenant . '/support-sso-dev.key';
    if (!is_file($secret_file)) {
        $pair = sodium_crypto_sign_keypair();
        $old = umask(0077);
        file_put_contents($secret_file, base64_encode(sodium_crypto_sign_secretkey($pair)) . "\n");
        umask($old);
        file_put_contents($tenant . '/support-sso-dev.pub', base64_encode(sodium_crypto_sign_publickey($pair)) . "\n");
    }
    $secret = trim((string) file_get_contents($secret_file));

    return [$secret, base64_encode(sodium_crypto_sign_publickey_from_secretkey((string) base64_decode($secret, true)))];
}

if (realpath((string) ($_SERVER['argv'][0] ?? '')) === __FILE__) {
    $args = array_slice($_SERVER['argv'], 1);
    $slug = (string) ($args[0] ?? '');
    $opt = static function (string $name, string $default) use ($args): string {
        $i = array_search('--' . $name, $args, true);

        return $i !== false && isset($args[$i + 1]) ? (string) $args[$i + 1] : $default;
    };
    $tenant = dirname(__DIR__) . '/dev/tenants/' . $slug;
    if (preg_match('/^[a-z0-9_-]+$/D', $slug) !== 1 || !is_file($tenant . '/.env')) {
        fwrite(STDERR, "usage: php tools/dev-support-pass.php <slug> [--base http://127.0.0.1:8096] [--email you@example.com]\n"
            . "(a local shop: dev/tenants/<slug>/.env)\n");
        exit(2);
    }
    [$secret] = rpos_dev_support_keys($tenant);
    $pass = \Radiance\SupportPass::mint($secret, $slug, $opt('email', 'dev@radianceph.test'), $opt('name', 'Radiance dev'), time());
    echo rtrim($opt('base', 'http://127.0.0.1:8096'), '/') . '/' . $slug . '/sso/support?pass=' . $pass . "\n";
}

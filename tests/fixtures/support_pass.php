<?php
/*
 * Radiance support, the system user (core/Support), signed in to a test shop that dev/router.php serves (#124): there
 * the shop trusts its own key (support-sso-dev.pub). The system user alone changes Settings' Tax, Stock and Setup tabs
 * (core/SettingsTabs), Item attributes, Notices and
 * who holds which module (core/Support::SYSTEM_ONLY), so the HTTP tests that set those up sign in this way.
 *   rpos_test_support_key($shop_dir)        writes the shop's key, gives the secret one
 *   rpos_test_support_sign_in($port, $slug, $jar, $secret)  signed in on the jar with a fresh pass (302)
 *   rpos_test_support_post($base, $jar, $pass)               a given pass, as the browser posts it
 */
function rpos_test_support_key(string $shop_dir): string
{
    $pair = sodium_crypto_sign_keypair();
    file_put_contents($shop_dir . '/support-sso-dev.pub', base64_encode(sodium_crypto_sign_publickey($pair)) . "\n");

    return base64_encode(sodium_crypto_sign_secretkey($pair));
}

/** A fresh pass for the shop */
function rpos_test_support_pass(string $secret, string $slug): string
{
    return \Radiance\SupportPass::mint($secret, $slug, 'villenabassi@gmail.com', 'Bassi', time());
}

/**
 * The pass handed to sso/support as the browser hands it: GET sso/support (the page that posts it, with the session's
 * form token), then POST the pass. $base: http://127.0.0.1:<port>/<slug>/
 * @return array{0: int, 1: array<string, string>, 2: string} the POST's status, headers (lowercase names) and body
 */
function rpos_test_support_post(string $base, string $jar, string $pass): array
{
    $send = static function (string $method, array $post) use ($base, $jar): array {
        $ch = curl_init($base . 'sso/support');
        $got = [];
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar,
            CURLOPT_HEADERFUNCTION => static function ($ch, string $h) use (&$got): int {
                $p = strpos($h, ':');
                if ($p !== false) {
                    $got[strtolower(trim(substr($h, 0, $p)))] = trim(substr($h, $p + 1));
                }

                return strlen($h);
            }] + ($method === 'POST' ? [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($post)] : []));
        $body = (string) curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        unset($ch);

        return [$status, $got, $body];
    };
    [, , $page] = $send('GET', []);
    preg_match('/name="csrf_token" value="([0-9a-f]+)"/', $page, $m);

    return $send('POST', ['pass' => $pass, 'csrf_token' => $m[1] ?? '']);
}

/** Radiance support signed in on the jar with a fresh pass: the POST's status (302) */
function rpos_test_support_sign_in(int $port, string $slug, string $jar, string $secret): int
{
    return rpos_test_support_post('http://127.0.0.1:' . $port . '/' . $slug . '/', $jar, rpos_test_support_pass($secret, $slug))[0];
}

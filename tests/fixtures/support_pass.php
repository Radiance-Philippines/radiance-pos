<?php
/*
 * Radiance support, the system user (core/Support), signed in to a test shop that dev/router.php serves (#124): there
 * the shop trusts its own key (support-sso-dev.pub). The system user alone changes Settings' Tax, Stock and Setup tabs
 * (core/SettingsTabs), Item attributes, Notices and
 * who holds which module (core/Support::SYSTEM_ONLY), so the HTTP tests that set those up sign in this way.
 *   rpos_test_support_key($shop_dir)        writes the shop's key, gives the secret one
 *   rpos_test_support_path($secret, $slug)  the sso/support address with a fresh pass (GET it with a cookie jar: 302)
 */
function rpos_test_support_key(string $shop_dir): string
{
    $pair = sodium_crypto_sign_keypair();
    file_put_contents($shop_dir . '/support-sso-dev.pub', base64_encode(sodium_crypto_sign_publickey($pair)) . "\n");

    return base64_encode(sodium_crypto_sign_secretkey($pair));
}

function rpos_test_support_path(string $secret, string $slug): string
{
    return 'sso/support?pass=' . \Radiance\SupportPass::mint($secret, $slug, 'villenabassi@gmail.com', 'Bassi', time());
}

<?php
/*
 * A fake Google for the tests (core/Google): an RSA key made here, its JWKS as Google publishes it, and id_tokens signed
 * with it. Nothing of it reaches the network: the unit tests answer core/Google's HTTP themselves (Google::$http), the
 * HTTP tests run tests/fixtures/google_stub.php beside the shop (ENV=local, the keys file's local_endpoints).
 */
const RPOS_TEST_GOOGLE_CLIENT = '123456789012-abcdefghijklmnopqrstuvwxyz012345.apps.googleusercontent.com';
const RPOS_TEST_GOOGLE_SECRET = 'GOCSPX-test-secret-not-a-real-one';
const RPOS_TEST_GOOGLE_KID = 'rpos-test-kid-1';

/** A new 2048-bit RSA key */
function rpos_test_google_key(): OpenSSLAsymmetricKey
{
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    if ($key === false) {
        throw new RuntimeException('no RSA key');
    }

    return $key;
}

function rpos_test_b64url(string $raw): string
{
    return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
}

/** The key's public half as Google's JWKS answers it */
function rpos_test_google_jwks(OpenSSLAsymmetricKey $key, string $kid = RPOS_TEST_GOOGLE_KID): array
{
    $rsa = openssl_pkey_get_details($key)['rsa'];

    return ['keys' => [['kty' => 'RSA', 'alg' => 'RS256', 'use' => 'sig', 'kid' => $kid, 'n' => rpos_test_b64url($rsa['n']), 'e' => rpos_test_b64url($rsa['e'])]]];
}

/** An id_token as Google signs it: RS256 by $key, these claims over a good default */
function rpos_test_google_token(OpenSSLAsymmetricKey $key, array $claims, string $kid = RPOS_TEST_GOOGLE_KID, string $alg = 'RS256'): string
{
    $now = time();
    $claims += ['iss' => 'https://accounts.google.com', 'aud' => RPOS_TEST_GOOGLE_CLIENT, 'azp' => RPOS_TEST_GOOGLE_CLIENT, 'sub' => '109876543210987654321',
        'email' => 'maria.cruz@gmail.com', 'email_verified' => true, 'iat' => $now, 'exp' => $now + 3600];
    $claims = array_filter($claims, static fn ($v): bool => $v !== null);
    $signed = rpos_test_b64url((string) json_encode(['alg' => $alg, 'kid' => $kid, 'typ' => 'JWT'])) . '.' . rpos_test_b64url((string) json_encode($claims));
    openssl_sign($signed, $sig, $key, OPENSSL_ALGO_SHA256);

    return $signed . '.' . rpos_test_b64url($sig);
}

/** The keys file's contents for a shop that uses the fake Google at $stub (http://127.0.0.1:<port>) */
function rpos_test_google_keys(?string $stub = null): array
{
    $keys = ['web' => ['client_id' => RPOS_TEST_GOOGLE_CLIENT, 'client_secret' => RPOS_TEST_GOOGLE_SECRET]];
    if ($stub !== null) {
        $keys['local_endpoints'] = ['auth' => $stub . '/auth', 'token' => $stub . '/token', 'jwks' => $stub . '/certs'];
    }

    return $keys;
}

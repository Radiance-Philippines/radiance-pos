<?php
use PHPUnit\Framework\TestCase;
use Radiance\Google;

/*
 * core/Google on its own (radiance-pos-apps docs/GOOGLE-SIGNIN.md §3.2, §3.3; migrations/0048): the keys file read and
 * checked, the round's address (PKCE S256 by RFC 7636's own vector, the state carrying the shop, the chooser always),
 * the code traded with the secret and the verifier, and the id_token's every check with a fake Google key: RS256 only,
 * the JWKS cached for its max-age and an unknown kid fetched again at most once a minute, iss, aud, azp, exp, iat, the
 * nonce, email_verified, sub. Also the masked email, the log's name for an unknown account, the web's limits.
 */
require_once __DIR__ . '/fixtures/google_fake.php';

final class GoogleTest extends TestCase
{
    private static ?OpenSSLAsymmetricKey $key = null;
    private string $cache = '';
    /** @var list<array{0: string, 1: string, 2: array}> the HTTP calls core/Google made */
    private array $calls = [];
    private string $jwks = '';
    private int $max_age = 600;

    protected function setUp(): void
    {
        self::$key ??= rpos_test_google_key();
        $this->cache = sys_get_temp_dir() . '/rpos-google-test-' . bin2hex(random_bytes(4));
        mkdir($this->cache, 0700, true);
        $this->jwks = (string) json_encode(rpos_test_google_jwks(self::$key));
        $this->calls = [];
        Google::use_config(rpos_test_google_keys());
        Google::$http = function (string $method, string $url, array $form): array {
            $this->calls[] = [$method, $url, $form];
            if ($method === 'GET') {
                return ['status' => 200, 'headers' => ['cache-control' => 'public, max-age=' . $this->max_age . ', must-revalidate'], 'body' => $this->jwks];
            }

            return ['status' => 200, 'headers' => [], 'body' => (string) json_encode(['id_token' => 'the.id.token', 'access_token' => 'x'])];
        };
    }

    protected function tearDown(): void
    {
        Google::$http = null;
        Google::forget();
        foreach (glob($this->cache . '/*') ?: [] as $f) {
            unlink($f);
        }
        @rmdir($this->cache);
    }

    private function verify(string $token, int $now, string $nonce = 'the-nonce'): array
    {
        return Google::verify($token, RPOS_TEST_GOOGLE_CLIENT, [RPOS_TEST_GOOGLE_CLIENT], $nonce, $now, $this->cache);
    }

    public function test_the_keys_file_is_checked_and_nothing_shows_without_it(): void
    {
        Google::use_config(null);
        $this->assertFalse(Google::configured());
        Google::use_config(['web' => ['client_id' => 'not-a-client', 'client_secret' => 's']]);
        $this->assertFalse(Google::configured(), 'a web client id that is not Google\'s');
        Google::use_config(['web' => ['client_id' => RPOS_TEST_GOOGLE_CLIENT, 'client_secret' => '']]);
        $this->assertFalse(Google::configured(), 'no secret');
        Google::use_config(rpos_test_google_keys('http://127.0.0.1:9') + ['redirect_uri' => 'https://posv3.radianceph.com/oauth/google',
            'android' => ['client_ids' => ['223456789012-abcdefghijklmnopqrstuvwxyz012345.apps.googleusercontent.com', 'nope']]]);
        $c = Google::config();
        $this->assertNotNull($c);
        $this->assertSame(Google::TOKEN_URI, $c['endpoints']['token'], 'a stand-in endpoint only on a local run (ENV=local)');
        $this->assertSame(Google::JWKS_URI, $c['endpoints']['jwks']);
        $this->assertSame(['223456789012-abcdefghijklmnopqrstuvwxyz012345.apps.googleusercontent.com'], $c['android'], 'W2\'s Android clients, checked');
        $this->assertSame('https://posv3.radianceph.com/oauth/google', Google::redirect_uri('http://anything/shop/'));
        Google::use_config(rpos_test_google_keys());
        $this->assertSame('https://posv3.radianceph.com/oauth/google', Google::redirect_uri('https://posv3.radianceph.com/jvmpharmacy/'), 'one redirect at the site root');
        $this->assertSame('http://127.0.0.1:8096/oauth/google', Google::redirect_uri('http://127.0.0.1:8096/demo/'));
        $this->assertFalse(Google::client_id_ok('123-abc.apps.googleusercontent.com.evil.com'));
    }

    public function test_a_round_s_address_carries_pkce_the_shop_and_the_chooser(): void
    {
        $this->assertSame('E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM', Google::pkce('dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk'), 'RFC 7636 appendix B');
        $now = 1762750000;
        $start = Google::start('jvmpharmacy', 'signin', 0, 'https://posv3.radianceph.com/jvmpharmacy/', $now);
        $round = $start['round'];
        $this->assertStringStartsWith(Google::AUTH_URI . '?', $start['url']);
        parse_str((string) parse_url($start['url'], PHP_URL_QUERY), $q);
        $this->assertSame(RPOS_TEST_GOOGLE_CLIENT, $q['client_id']);
        $this->assertSame('https://posv3.radianceph.com/oauth/google', $q['redirect_uri']);
        $this->assertSame(['code', 'openid email profile', 'S256', 'select_account'], [$q['response_type'], $q['scope'], $q['code_challenge_method'], $q['prompt']]);
        $this->assertSame($round['state'], $q['state']);
        $this->assertMatchesRegularExpression('/^jvmpharmacy\.[A-Za-z0-9_-]{43}$/D', $round['state'], 'the shop before the first dot (the bouncer reads it)');
        $this->assertSame($round['nonce'], $q['nonce']);
        $this->assertSame(Google::pkce($round['verifier']), $q['code_challenge']);
        $this->assertArrayNotHasKey('login_hint', $q);
        $this->assertArrayNotHasKey('hd', $q);
        $this->assertSame(['signin', 0, $now + 600], [$round['purpose'], $round['person_id'], $round['until']]);
        $again = Google::start('jvmpharmacy', 'link', 3, 'https://posv3.radianceph.com/jvmpharmacy/', $now)['round'];
        $this->assertNotSame($round['state'], $again['state'], 'every round its own');
        $this->assertNotSame($round['verifier'], $again['verifier']);
        $this->assertSame(['link', 3], [$again['purpose'], $again['person_id']]);
    }

    public function test_the_code_is_traded_with_the_secret_and_the_verifier(): void
    {
        $this->assertSame('the.id.token', Google::exchange('4/0AQSTgQ-code', 'the-verifier', 'https://posv3.radianceph.com/demo/'));
        [$method, $url, $form] = $this->calls[0];
        $this->assertSame(['POST', Google::TOKEN_URI], [$method, $url]);
        $this->assertSame(['code' => '4/0AQSTgQ-code', 'client_id' => RPOS_TEST_GOOGLE_CLIENT, 'client_secret' => RPOS_TEST_GOOGLE_SECRET,
            'redirect_uri' => 'https://posv3.radianceph.com/oauth/google', 'grant_type' => 'authorization_code', 'code_verifier' => 'the-verifier'], $form);
        $this->assertNull(Google::exchange('', 'v', 'https://x/'), 'no code');
        Google::$http = static fn (): array => ['status' => 400, 'headers' => [], 'body' => '{"error":"invalid_grant"}'];
        $this->assertNull(Google::exchange('code', 'v', 'https://x/'));
    }

    public function test_a_good_id_token_and_every_check_that_refuses_one(): void
    {
        $now = time();
        $good = fn (array $claims = [], string $kid = RPOS_TEST_GOOGLE_KID, string $alg = 'RS256'): string => rpos_test_google_token(self::$key, $claims + ['nonce' => 'the-nonce'], $kid, $alg);
        $this->assertSame(['ok' => true, 'error' => null, 'sub' => '109876543210987654321', 'email' => 'maria.cruz@gmail.com'], $this->verify($good(['email' => 'Maria.Cruz@Gmail.com']), $now));
        $this->assertTrue($this->verify($good(['iss' => 'accounts.google.com']), $now)['ok'], 'both of Google\'s issuers');
        $this->assertTrue($this->verify($good(['email_verified' => 'true']), $now)['ok']);
        $refused = [
            'format' => 'not-a-token',
            'alg' => $good([], RPOS_TEST_GOOGLE_KID, 'HS256'),
            'key' => $good([], 'a-kid-google-never-had'),
            'iss' => $good(['iss' => 'https://evil.example']),
            'aud' => $good(['aud' => '999999999999-abcdefghijklmnopqrstuvwxyz012345.apps.googleusercontent.com']),
            'azp' => $good(['azp' => '999999999999-abcdefghijklmnopqrstuvwxyz012345.apps.googleusercontent.com']),
            'exp' => $good(['exp' => $now - 61]),
            'iat' => $good(['iat' => $now + 61]),
            'nonce' => $good(['nonce' => 'another-round']),
            'email' => $good(['email_verified' => false]),
            'sub' => $good(['sub' => '']),
        ];
        foreach ($refused as $error => $token) {
            $this->assertSame(['ok' => false, 'error' => $error], $this->verify($token, $now), $error);
        }
        $this->assertSame('iat', $this->verify($good(['iat' => $now - 601, 'exp' => $now + 3000]), $now)['error'], 'at most 10 minutes old');
        $this->assertTrue($this->verify($good(['exp' => $now - 30]), $now)['ok'], 'a minute of the clocks\' slack');
        $this->assertSame('nonce', $this->verify($good(['nonce' => null]), $now)['error'], 'a token without the round\'s nonce');
        // another key's signature over the same claims
        $other = rpos_test_google_key();
        $this->assertSame('signature', $this->verify(rpos_test_google_token($other, ['nonce' => 'the-nonce']), $now)['error']);
        $parts = explode('.', $good());
        $parts[1] = rpos_test_b64url((string) json_encode(['sub' => 'someone-else', 'nonce' => 'the-nonce'] + json_decode((string) Google::unb64url($parts[1]), true)));
        $this->assertSame('signature', $this->verify(implode('.', $parts), $now)['error'], 'claims changed after signing');
    }

    public function test_google_s_keys_are_cached_for_their_max_age_and_an_unknown_kid_waits_a_minute(): void
    {
        $now = time();
        $token = rpos_test_google_token(self::$key, ['nonce' => 'n']);
        $gets = fn (): int => count(array_filter($this->calls, static fn (array $c): bool => $c[0] === 'GET'));
        $this->assertTrue($this->verify($token, $now, 'n')['ok']);
        $this->assertTrue($this->verify($token, $now + 10, 'n')['ok']);
        $this->assertSame(1, $gets(), 'fetched once, then cached');
        $this->assertSame(Google::JWKS_URI, $this->calls[0][1]);
        $this->assertFileExists($this->cache . '/google-jwks.json');
        // an unknown kid (Google turned its keys): fetched again, but at most once a minute
        $unknown = rpos_test_google_token(self::$key, ['nonce' => 'n'], 'turned-kid');
        $this->assertSame('key', $this->verify($unknown, $now + 20, 'n')['error']);
        $this->assertSame(1, $gets(), 'within the minute: not fetched again');
        $this->assertSame('key', $this->verify($unknown, $now + 70, 'n')['error']);
        $this->assertSame(2, $gets(), 'a minute later: fetched again');
        // past the max-age: fetched again
        $this->assertTrue($this->verify(rpos_test_google_token(self::$key, ['nonce' => 'n', 'iat' => $now + 700]), $now + 701, 'n')['ok']);
        $this->assertSame(3, $gets());
        // Google unreachable: the keys it last gave still check
        Google::$http = static fn (): array => ['status' => 0, 'headers' => [], 'body' => ''];
        $this->assertTrue($this->verify(rpos_test_google_token(self::$key, ['nonce' => 'n', 'iat' => $now + 2000]), $now + 2001, 'n')['ok']);
    }

    public function test_the_masked_email_the_log_s_name_and_the_web_s_limits(): void
    {
        $this->assertSame('ma•••@gmail.com', Google::mask('maria.cruz@gmail.com'));
        $this->assertSame('j•••@yahoo.com', Google::mask('jo@yahoo.com'));
        $this->assertMatchesRegularExpression('/^sub#[0-9a-f]{8}$/D', Google::refused_sub('109876543210987654321'));
        $this->assertStringNotContainsString('109876543210987654321', Google::refused_sub('109876543210987654321'));
        $who = 'ip:test-' . bin2hex(random_bytes(6));
        $now = time();
        for ($i = 0; $i < Google::ROUNDS; $i++) {
            $this->assertTrue(Google::take($who, 'round', Google::ROUNDS, Google::ROUND_WINDOW, $now), 'round ' . ($i + 1));
        }
        $this->assertFalse(Google::take($who, 'round', Google::ROUNDS, Google::ROUND_WINDOW, $now), 'the 11th in 10 minutes waits');
        $this->assertTrue(Google::take($who, 'round', Google::ROUNDS, Google::ROUND_WINDOW, $now + Google::ROUND_WINDOW + 1), 'later, again');
        $this->assertFalse(Google::used_up($who, 'refused', Google::REFUSED, Google::REFUSED_WINDOW, $now));
        foreach (glob(Google::tries_dir() . '/' . hash('sha256', 'rpos-google|' . $who) . '.json') ?: [] as $f) {
            unlink($f);
        }
        $this->assertSame('rpos_own_local', Google::own_cookie());
        // the cookie is signed with the shop's key: a browser can't mark itself by writing it (Aikido)
        $key = 'the shop ENCRYPTION_KEY';
        $value = Google::own_value($key);
        $this->assertTrue(Google::own_device(['rpos_own_local' => $value], $key));
        $this->assertFalse(Google::own_device(['rpos_own_local' => '1'], $key), 'the old plain mark no longer counts');
        $this->assertFalse(Google::own_device(['rpos_own_local' => 'yes'], $key));
        $this->assertFalse(Google::own_device(['rpos_own_local' => substr($value, 0, -1) . (substr($value, -1) === 'A' ? 'B' : 'A')], $key), 'a changed signature');
        $this->assertFalse(Google::own_device(['rpos_own_local' => $value], str_repeat('x', 32)), 'another shop key');
        $this->assertFalse(Google::own_device(['rpos_own_local' => $value], ''), 'no key: no own device');
        $this->assertSame('', Google::own_value(''));
    }
}

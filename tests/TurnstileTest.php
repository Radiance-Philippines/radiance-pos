<?php
use PHPUnit\Framework\TestCase;
use Radiance\Turnstile;

/*
 * Cloudflare Turnstile on the sign-in page (core/Turnstile, migrations/0079): a siteverify answer lets the sign-in go on
 * only with success true, the sign-in page's "login" action and the host this shop is served at; an empty, oversized
 * or missing-secret token never reaches Cloudflare.
 */
final class TurnstileTest extends TestCase
{
    public function test_an_answer_passes_only_with_success_the_login_action_and_this_host(): void
    {
        $good = ['success' => true, 'action' => 'login', 'hostname' => 'posv3.radianceph.com'];
        $this->assertTrue(Turnstile::passed($good, 'posv3.radianceph.com'));
        $this->assertTrue(Turnstile::passed($good, 'POSV3.radianceph.com'), 'a host is the same whatever its case');
        $this->assertFalse(Turnstile::passed(['success' => false] + $good, 'posv3.radianceph.com'), 'refused by Cloudflare');
        $this->assertFalse(Turnstile::passed(['success' => 'true'] + $good, 'posv3.radianceph.com'), 'only a real true');
        $this->assertFalse(Turnstile::passed(['action' => 'signup'] + $good, 'posv3.radianceph.com'), 'a token made for another form');
        $this->assertFalse(Turnstile::passed(['hostname' => 'evil.example'] + $good, 'posv3.radianceph.com'), 'a token from another site');
        $this->assertFalse(Turnstile::passed($good, ''), 'no host known: refused');
        $this->assertFalse(Turnstile::passed(null, 'posv3.radianceph.com'), 'no answer (not JSON)');
        $this->assertFalse(Turnstile::passed(['action' => 'login', 'hostname' => 'posv3.radianceph.com'], 'posv3.radianceph.com'), 'no success field');
    }

    public function test_no_token_a_long_one_or_no_secret_is_refused_without_asking(): void
    {
        $this->assertFalse(Turnstile::verify('', 'a-secret', 'shop.test'));
        $this->assertFalse(Turnstile::verify(str_repeat('a', Turnstile::MAX_TOKEN + 1), 'a-secret', 'shop.test'));
        $this->assertFalse(Turnstile::verify('a-token', '', 'shop.test'));
    }
}

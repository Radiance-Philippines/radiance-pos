<?php
use PHPUnit\Framework\TestCase;
use Radiance\SecureUrl;

/*
 * core/SecureUrl (Aikido, plaintext transport): a bearer token or a shop's events go over HTTPS, or plain HTTP to this
 * machine only
 */
final class SecureUrlTest extends TestCase
{
    public function test_https_anywhere_plain_http_only_to_this_machine(): void
    {
        foreach (['https://live.radianceph.com:8443', 'HTTPS://hub.radianceph.com/pos/push', 'http://127.0.0.1:8080', 'http://127.4.5.6', 'http://localhost:9000/x', 'http://[::1]:7000', 'http://[0:0:0:0:0:0:0:1]'] as $url) {
            $this->assertTrue(SecureUrl::ok($url), $url);
        }
        foreach (['http://hub.radianceph.com', 'http://10.0.0.5', 'http://128.0.0.1', 'http://127.0.0.1.example.com', 'http://localhost.example.com', 'http://[::2]', 'ftp://127.0.0.1', 'javascript:alert(1)', '', '//127.0.0.1'] as $url) {
            $this->assertFalse(SecureUrl::ok($url), $url);
        }
    }

    public function test_a_request_over_https_through_the_hosts_proxy_or_from_this_machine(): void
    {
        $plain = ['REMOTE_ADDR' => '203.0.113.9'];
        $this->assertFalse(SecureUrl::request($plain));
        $this->assertFalse(SecureUrl::request($plain + ['HTTPS' => 'off']));
        $this->assertFalse(SecureUrl::request($plain + ['HTTP_X_FORWARDED_PROTO' => 'http']));
        $this->assertTrue(SecureUrl::request($plain + ['HTTPS' => 'on']));
        $this->assertTrue(SecureUrl::request($plain + ['HTTP_X_FORWARDED_PROTO' => 'HTTPS']));
        $this->assertTrue(SecureUrl::request($plain + ['HTTP_FRONT_END_HTTPS' => 'on']));
        $this->assertTrue(SecureUrl::request(['REMOTE_ADDR' => '127.0.0.1']));
        $this->assertTrue(SecureUrl::request(['REMOTE_ADDR' => '::1']));
        $this->assertFalse(SecureUrl::request([]));
    }
}

<?php
namespace Radiance;

/**
 * Whether an address may carry a bearer token or a shop's data (Aikido, plaintext transport): HTTPS, or plain HTTP only
 * to this machine (localhost, 127.0.0.0/8, ::1), where nothing crosses a network. Used by the Flow and the live hub's
 * configs (core/Flow/Config, core/LiveHubPush). Unit-tested: tests/SecureUrlTest.php.
 */
final class SecureUrl
{
    public static function ok(string $url): bool
    {
        $parts = parse_url($url);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            return false;
        }
        $scheme = strtolower($parts['scheme']);
        if ($scheme === 'https') {
            return true;
        }

        return $scheme === 'http' && self::loopback(trim($parts['host'], '[]'));
    }

    /**
     * Whether a request came over HTTPS as CodeIgniter's is_https() decides it (HTTPS on, or the host's proxy saying
     * X-Forwarded-Proto: https or Front-End-Https), or from this machine. A client that forges the proxy's header only
     * sends its own words in the clear; the header is the shop's host's word that the edge was HTTPS.
     * @param array<string, mixed> $server $_SERVER
     */
    public static function request(array $server): bool
    {
        $on = static fn (string $key): bool => !empty($server[$key]) && strtolower((string) $server[$key]) !== 'off';

        return $on('HTTPS') || $on('HTTP_FRONT_END_HTTPS') || strtolower((string) ($server['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https'
            || self::loopback(trim((string) ($server['REMOTE_ADDR'] ?? ''), '[]'));
    }

    /** localhost, an IPv4 address in 127.0.0.0/8, or ::1 */
    public static function loopback(string $host): bool
    {
        $host = strtolower($host);
        if ($host === 'localhost') {
            return true;
        }
        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return str_starts_with($host, '127.');
        }

        return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false && inet_pton($host) === inet_pton('::1');
    }
}

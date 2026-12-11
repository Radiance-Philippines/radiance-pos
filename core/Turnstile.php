<?php
namespace Radiance;

/**
 * Cloudflare Turnstile on the sign-in page (Settings > General: turnstile_enable, turnstile_site_key,
 * turnstile_secret_key; it replaced Google reCAPTCHA, migrations/0079). The page's widget posts cf-turnstile-response;
 * verify() asks Cloudflare's siteverify and lets the sign-in go on only on success, with the sign-in page's "login"
 * action and the host this shop is served at. No answer, an error or anything else refuses (fail closed); a staging
 * copy never asks (core/Staging).
 */
final class Turnstile
{
    public const SITEVERIFY = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';

    /** The widget's action on the sign-in page, checked in the answer */
    public const ACTION = 'login';

    /** A token longer than this is not one (Cloudflare's own limit) */
    public const MAX_TOKEN = 2048;

    /** Whether the token from the sign-in form passes, for this shop's secret key and host */
    public static function verify(string $response, string $secret, string $host, string $ip = ''): bool
    {
        if ($response === '' || Staging::refuse('turnstile') || strlen($response) > self::MAX_TOKEN || $secret === '' || !function_exists('curl_init')) {
            return false;
        }
        $ch = curl_init(self::SITEVERIFY);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query(['secret' => $secret, 'response' => $response, 'remoteip' => $ip]),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 10,
        ]);
        $body = curl_exec($ch);
        if (!is_string($body) || (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE) !== 200) {
            return false;
        }

        return self::passed(json_decode($body, true), $host);
    }

    /** Whether a siteverify answer passes: success true, the sign-in page's action, the host this shop is served at */
    public static function passed(mixed $answer, string $host): bool
    {
        return is_array($answer) && ($answer['success'] ?? false) === true && ($answer['action'] ?? null) === self::ACTION
            && $host !== '' && strtolower((string) ($answer['hostname'] ?? '')) === strtolower($host);
    }
}

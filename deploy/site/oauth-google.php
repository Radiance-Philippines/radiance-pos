<?php
/*
 * Google's one redirect for every shop (radiance-pos-apps docs/GOOGLE-SIGNIN.md §3.1): https://posv3.radianceph.com/
 * oauth/google, installed by deploy/site.sh as public_html/oauth/google/index.php. Google matches a redirect exactly and
 * each is added by hand, so the shop rides in the round's state ("<slug>.<random>", core/Google::start): this page reads
 * the slug before the first "." and answers 303 to /<slug>/login/google_return with the same query, where the shop's own
 * session decides. It holds nothing: no secret, no database, no log. Anything else gets the site's Not found page.
 * Locally dev/router.php runs it with $rpos_oauth_shop (a shop is dev/tenants/<slug>/.env).
 */
(static function (): void {
    header('Cache-Control: no-store');
    header('Referrer-Policy: no-referrer');
    header('X-Content-Type-Options: nosniff');
    $root = dirname(__DIR__, 2);
    $state = is_string($_GET['state'] ?? null) ? $_GET['state'] : '';
    $dot = strpos($state, '.');
    $slug = $dot === false ? '' : substr($state, 0, $dot);
    $is_shop = $GLOBALS['rpos_oauth_shop'] ?? static fn (string $slug): bool => is_file($root . '/' . $slug . '/index.php')
        && str_contains((string) @file_get_contents($root . '/' . $slug . '/index.php', false, null, 0, 4096), 'RPOS_TENANT');
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET' || preg_match('/^[a-z0-9_-]{1,40}$/D', $slug) !== 1 || !$is_shop($slug)) {
        http_response_code(404);
        header('Content-Type: text/html; charset=utf-8');
        $page = $root . '/not-found.html';
        echo is_file($page) ? (string) file_get_contents($page) : 'Not found';

        return;
    }
    $query = (string) ($_SERVER['QUERY_STRING'] ?? '');
    header('Location: /' . $slug . '/login/google_return' . ($query !== '' ? '?' . $query : ''), true, 303);
})();

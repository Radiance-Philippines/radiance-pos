<?php
/*
 * The testing container's router (Dockerfile.vercel): the site's root opens the test shop; everything else is the local
 * router, which serves /<shop>/ from dev/tenants/<shop> (there, only "test").
 */
$uri = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
if ($uri === '/' || $uri === '') {
    header('Location: /test/', true, 302);

    return true;
}
if ($uri === '/healthz') {
    header('Content-Type: text/plain');
    echo 'ok';

    return true;
}

return require_once dirname(__DIR__, 2) . '/dev/router.php';

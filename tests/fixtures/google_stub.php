<?php
/*
 * A stand-in Google for tests/GoogleHttpTest: php -S 127.0.0.1:<port> tests/fixtures/google_stub.php, GOOGLE_STUB_DIR the
 * folder it shares with the test.
 *   GET  /certs   jwks.json, as Google answers it (Cache-Control: max-age=300); each fetch counted in certs.count
 *   POST /token   each request kept (token-requests.json, a list of its form); answers {id_token} from next-id-token,
 *                 taken once; without one 400 invalid_grant
 */
$dir = (string) getenv('GOOGLE_STUB_DIR');
$path = (string) parse_url((string) $_SERVER['REQUEST_URI'], PHP_URL_PATH);
header('Content-Type: application/json');
if ($dir === '' || !is_dir($dir)) {
    http_response_code(500);
    echo '{"error":"no stub folder"}';

    return true;
}
if ($path === '/certs') {
    file_put_contents($dir . '/certs.count', (string) ((int) @file_get_contents($dir . '/certs.count') + 1));
    header('Cache-Control: public, max-age=300, must-revalidate, no-transform');
    echo (string) @file_get_contents($dir . '/jwks.json');

    return true;
}
if ($path === '/token' && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $seen = json_decode((string) @file_get_contents($dir . '/token-requests.json'), true);
    $seen = is_array($seen) ? $seen : [];
    $seen[] = $_POST;
    file_put_contents($dir . '/token-requests.json', (string) json_encode($seen));
    $next = $dir . '/next-id-token';
    if (!is_file($next)) {
        http_response_code(400);
        echo '{"error":"invalid_grant"}';

        return true;
    }
    $token = trim((string) file_get_contents($next));
    unlink($next);
    echo json_encode(['access_token' => 'ya29.test', 'expires_in' => 3599, 'id_token' => $token, 'scope' => 'openid email profile', 'token_type' => 'Bearer']);

    return true;
}
http_response_code(404);
echo '{"error":"not found"}';

return true;
